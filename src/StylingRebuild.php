<?php
namespace CacheManagerForCloudPanel;

/**
 * Builds Elementor's styling for every page on the server, in the background, and
 * clears the page cache once it is done, so no visitor or bot gets a page without
 * its styling, and the page cache does not keep one.
 *
 * Two ways in:
 * - "Regenerate Elementor CSS": the styling is built again in place. Pages keep
 *   their current styling until the new one replaces it.
 * - Elementor deleting all styling itself (its Tools screen, a plugin switched on,
 *   off or updated): cached pages may link to the CSS files just deleted, so the
 *   page cache is cleared at once, and the styling is built again in the
 *   background. Meanwhile PublicPage keeps the Companion's page cache from storing
 *   pages (holding()); CloudPanel's own Varnish has no such signal, and the clear
 *   at the end removes anything it stored in between.
 * When the styling is built, the page cache is cleared through InvalidationQueue
 * (recorded and retried until the server confirms) and the key pages are warmed.
 *
 * The work runs in batches of WP-Cron single events (BackgroundTask), each within
 * a time budget, the next one started as the last ends. The job lives in its own options row,
 * read and written with SQL so that a save applies only to the job it belongs
 * to: a job replaced (Elementor cleared again) or cancelled meanwhile is never
 * written back. Documents being built are recorded first; if a request dies on
 * one (a PHP time limit, a fatal error in one page), it is retried once on its
 * own, then skipped and reported, so one bad page cannot stall the rebuild.
 */
final class StylingRebuild
{
    public const HOOK = 'cache_manager_for_cloudpanel_styling';
    public const JOB_OPTION = 'cache_manager_for_cloudpanel_styling';
    public const LOCK_OPTION = 'cache_manager_for_cloudpanel_styling_lock';
    public const LAST_OPTION = 'cache_manager_for_cloudpanel_last_styling';

    /** Seconds a batch keeps starting documents; each takes well under a second. */
    private const TIME_BUDGET = 20;
    /** Documents built per round of a batch. */
    private const CHUNK = 5;
    /** A lock older than this belongs to a batch that died (live batches renew it every round). */
    private const LOCK_TIMEOUT = 120;
    /** A job that has not moved for this long is started again from the dashboard. */
    private const STALL_AFTER = 120;
    /** The page cache stops being held after this long without progress, so it is never left off. */
    private const HOLD_LIMIT = 900;
    /** A document that stopped this many requests is skipped. */
    private const MAX_TRIES = 2;
    /** Problems kept in the job and in the record of the last rebuild. */
    private const LISTED = 20;

    /** Set while this plugin is deactivated: Elementor clears its styling on "deactivated_plugin". */
    private static bool $stopped = false;
    private string $lockToken = '';

    public function __construct(
        private ElementorStyling $styling,
        private InvalidationQueue $queue,
        private CacheWarmer $warmer,
    ) {}

    public function register(): void
    {
        add_action(self::HOOK, [$this, 'run']);
        add_action(ElementorStyling::CLEARED_HOOK, [$this, 'cleared']);
        add_action('admin_init', [$this, 'resume']);
    }

    /** Ignore Elementor's clears for the rest of this request (deactivation). */
    public static function stop(): void
    {
        self::$stopped = true;
    }

    /** Elementor deleted all of its styling. */
    public function cleared(): void
    {
        if (self::$stopped) {
            return;
        }
        // Cached pages may link to the CSS files just deleted.
        $this->queue->enqueue();
        $this->start(true);
    }

    /**
     * Start building every document's styling, replacing a rebuild in progress.
     *
     * @param bool $afterClear Elementor deleted the styling first (the page cache is
     *                         held until it is built again).
     * @return int Documents to build; 0 when Elementor is not active or has none
     *             (nothing is started then).
     */
    public function start(bool $afterClear): int
    {
        global $wpdb;
        $documents = $this->styling->active() ? $this->styling->documents() : [];
        if (!$documents) {
            return 0;
        }
        $job = [
            'id' => wp_generate_uuid4(),
            'revision' => 0,
            'after_clear' => $afterClear,
            'queue' => $documents,
            'retry' => [],
            'current' => [],
            'tries' => [],
            'total' => count($documents),
            'done' => 0,
            'built' => 0,
            'problems' => [],
            'started' => time(),
            'updated' => time(),
        ];
        $wpdb->query($wpdb->prepare(
            "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')
            ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)",
            self::JOB_OPTION,
            maybe_serialize($job)
        ));
        wp_cache_delete(self::JOB_OPTION, 'options');
        $this->schedule();
        return count($documents);
    }

    /** Remove the job (deactivation). */
    public static function cancel(): void
    {
        delete_option(self::JOB_OPTION);
        delete_option(self::LOCK_OPTION);
    }

    /** WP-Cron callback: one batch, then hand over to the next. */
    public function run(): void
    {
        if (!$this->lock()) {
            return;
        }
        $deadline = time() + self::TIME_BUDGET;
        $first = true;
        $handOver = true;
        try {
            while (time() < $deadline) {
                // Renewed every round: a batch whose lock was taken over stops at
                // once, so two batches never build together.
                if (!$this->keepLock()) {
                    $handOver = false;
                    break;
                }
                $job = self::job();
                if ($job === null) {
                    break;
                }
                $id = (string) $job['id'];
                if ($first) {
                    $job = self::recover($job);
                    $first = false;
                }
                $job = $this->work($job);
                if ($job === null || (!self::finished($job) && !self::save($job))) {
                    // A replaced job hands over to its successor; one that could not
                    // be saved although it is still stored waits for the dashboard
                    // to start it again (resume()) rather than spinning.
                    $handOver = self::replaced($id);
                    break;
                }
                if (self::finished($job)) {
                    $this->finish($job);
                    break;
                }
            }
        } finally {
            $this->unlock();
        }
        if ($handOver && self::job() !== null) {
            $this->schedule();
        }
    }

    /** Start a stalled job again when an administrator opens the dashboard (a site whose cron missed it). */
    public function resume(): void
    {
        if (!current_user_can('manage_options') || wp_next_scheduled(self::HOOK)) {
            return;
        }
        $job = self::job();
        if ($job !== null && time() - (int) $job['updated'] > self::STALL_AFTER && !$this->locked()) {
            $this->schedule();
        }
    }

    /**
     * Whether the page cache must not store pages right now: Elementor deleted the
     * styling and it is still being built. Lifts after HOLD_LIMIT without progress.
     */
    public function holding(): bool
    {
        $job = self::job();
        return $job !== null && $job['after_clear'] && time() - (int) $job['updated'] < self::HOLD_LIMIT;
    }

    /**
     * The rebuild in progress, or the last one, for the status card.
     *
     * @return array{running: bool, done: int, total: int, built: int, problems: list<string>, finished: int}|null
     */
    public function progress(): ?array
    {
        $job = self::job();
        if ($job !== null) {
            return ['running' => true, 'done' => (int) $job['done'], 'total' => (int) $job['total'],
                'built' => (int) $job['built'], 'problems' => (array) $job['problems'], 'finished' => 0];
        }
        $last = get_option(self::LAST_OPTION);
        if (!is_array($last) || !isset($last['finished'], $last['total'], $last['built'])) {
            return null;
        }
        return ['running' => false, 'done' => (int) $last['total'], 'total' => (int) $last['total'],
            'built' => (int) $last['built'], 'problems' => (array) ($last['problems'] ?? []), 'finished' => (int) $last['finished']];
    }

    /**
     * One round: the next documents (a retried one alone), recorded as in progress
     * before they are built.
     *
     * @return array<string, mixed>|null The job, or null when it was replaced meanwhile.
     */
    private function work(array $job): ?array
    {
        $items = $job['retry'] ? [array_shift($job['retry'])] : array_splice($job['queue'], 0, self::CHUNK);
        if (!$items) {
            return $job;
        }
        $job['current'] = $items;
        if (!self::save($job)) {
            return null;
        }
        foreach ($items as $id) {
            $error = $this->styling->rebuild((int) $id);
            if ($error === '') {
                $job['built']++;
            } else {
                $job['problems'][] = $error;
            }
            $job['done']++;
        }
        $job['current'] = [];
        return $job;
    }

    /**
     * Documents still marked as in progress belong to a batch that stopped before
     * finishing them. Each is retried once on its own; one that stops a request
     * again is reported and skipped.
     */
    private static function recover(array $job): array
    {
        foreach ((array) $job['current'] as $id) {
            $job['tries'][$id] = (int) ($job['tries'][$id] ?? 0) + 1;
            if ($job['tries'][$id] >= self::MAX_TRIES) {
                $job['problems'][] = sprintf(
                    /* translators: 1: page title, 2: post ID */
                    __('The styling of "%1$s" (#%2$d) was skipped: building it stopped the server twice.', 'cache-manager-for-cloudpanel'),
                    get_the_title((int) $id),
                    (int) $id
                );
                $job['done']++;
            } else {
                $job['retry'][] = $id;
            }
        }
        $job['current'] = [];
        return $job;
    }

    private static function finished(array $job): bool
    {
        return !$job['queue'] && !$job['retry'];
    }

    /** Close the job, clear the page cache and warm the key pages. */
    private function finish(array $job): void
    {
        global $wpdb;
        $closed = $wpdb->query($wpdb->prepare(
            "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value LIKE %s",
            self::JOB_OPTION,
            self::idPattern((string) $job['id'])
        ));
        wp_cache_delete(self::JOB_OPTION, 'options');
        if ((int) $closed !== 1) {
            return; // Replaced or cancelled meanwhile: the newer job finishes instead.
        }
        // A clear the server did not confirm stays queued and is retried; warming
        // before it is confirmed would only reload the old pages.
        $cleared = $this->queue->clearNow();
        update_option(self::LAST_OPTION, [
            'started' => (int) $job['started'],
            'finished' => time(),
            'total' => (int) $job['total'],
            'built' => (int) $job['built'],
            'problems' => array_slice((array) $job['problems'], 0, self::LISTED),
            'cleared' => $cleared,
            'warmed' => $cleared ? $this->warmer->schedule() : 0,
        ], false);
    }

    /** The next batch, as soon as this request ends. */
    private function schedule(): void
    {
        BackgroundTask::queue(self::HOOK);
    }

    /** @return array<string, mixed>|null The job as stored now, never from a cache. */
    private static function job(): ?array
    {
        global $wpdb;
        $raw = $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::JOB_OPTION));
        $job = $raw === null ? null : maybe_unserialize($raw);
        return is_array($job) && isset($job['id'], $job['queue']) ? $job : null;
    }

    /**
     * Save the job only if it is still the one stored. Every save changes the row
     * (the revision), so "no row changed" can only mean "not this job any more".
     */
    private static function save(array &$job): bool
    {
        global $wpdb;
        $job['problems'] = array_slice((array) $job['problems'], 0, self::LISTED);
        $job['updated'] = time();
        $job['revision'] = (int) $job['revision'] + 1;
        $saved = $wpdb->query($wpdb->prepare(
            "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value LIKE %s",
            maybe_serialize($job),
            self::JOB_OPTION,
            self::idPattern((string) $job['id'])
        ));
        wp_cache_delete(self::JOB_OPTION, 'options');
        return (int) $saved === 1;
    }

    private static function replaced(string $id): bool
    {
        $now = self::job();
        return $now === null || (string) $now['id'] !== $id;
    }

    private static function idPattern(string $id): string
    {
        global $wpdb;
        return '%' . $wpdb->esc_like(serialize('id') . serialize($id)) . '%';
    }

    /**
     * Take the lock: a row holding "<time>|<this batch's token>", inserted only if
     * it does not exist, so two batches never both win.
     */
    private function lock(): bool
    {
        global $wpdb;
        $token = wp_generate_password(20, false, false);
        $value = time() . '|' . $token;
        $inserted = $wpdb->query($wpdb->prepare(
            "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
            self::LOCK_OPTION,
            $value
        ));
        if ((int) $inserted !== 1) {
            // A batch that died leaves its lock; take it over only if it is still
            // the same stale value, as another batch may be taking it at this moment.
            $held = self::lockValue();
            if ($held === null || time() - (int) $held <= self::LOCK_TIMEOUT || (int) $wpdb->query($wpdb->prepare(
                "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s",
                $value,
                self::LOCK_OPTION,
                $held
            )) !== 1) {
                return false;
            }
        }
        $this->lockToken = $token;
        return true;
    }

    /** Renew this batch's lock; false when it is no longer this batch's. */
    private function keepLock(): bool
    {
        global $wpdb;
        $held = self::lockValue();
        if ($held === null || !str_ends_with($held, '|' . $this->lockToken)) {
            return false;
        }
        $renewed = time() . '|' . $this->lockToken;
        if ($renewed !== $held) {
            $wpdb->query($wpdb->prepare(
                "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s",
                $renewed,
                self::LOCK_OPTION,
                $held
            ));
        }
        return true;
    }

    /** Release the lock, if it is still this batch's. */
    private function unlock(): void
    {
        global $wpdb;
        $wpdb->query($wpdb->prepare(
            "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value LIKE %s",
            self::LOCK_OPTION,
            '%|' . $wpdb->esc_like($this->lockToken)
        ));
        $this->lockToken = '';
    }

    private function locked(): bool
    {
        $held = self::lockValue();
        return $held !== null && time() - (int) $held <= self::LOCK_TIMEOUT;
    }

    private static function lockValue(): ?string
    {
        global $wpdb;
        $held = $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::LOCK_OPTION));
        return $held === null ? null : (string) $held;
    }
}
