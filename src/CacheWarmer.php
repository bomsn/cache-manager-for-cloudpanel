<?php
namespace CacheManagerForCloudPanel;

/**
 * Preloads key pages after the page cache is cleared, so the first visitors after
 * a clear get cached pages instead of waiting for WordPress to build them.
 *
 * Each page's result is read from the page cache's own answer (see
 * PageCacheServer::kept()): stored, not stored, or unconfirmed when the response
 * carries no signal. A page is never counted as stored on a 200 alone.
 */
final class CacheWarmer
{
    public const HOOK = 'cache_manager_for_cloudpanel_warm';
    public const LAST_OPTION = 'cache_manager_for_cloudpanel_last_warm';

    public const STORED = 'stored';
    public const NOT_STORED = 'not_stored';
    public const UNCONFIRMED = 'unconfirmed';
    public const FAILED = 'failed';

    /**
     * Seconds a run keeps starting new pages. With the 5-second request limit a
     * run ends within about 26 seconds, inside the usual 30-second PHP limit; the
     * pages left are warmed by the next run.
     */
    private const TIME_BUDGET = 20;
    private const TIMEOUT = 5;
    /** A short pause between pages keeps warming from competing with real visitors. */
    private const PAUSE_MICROSECONDS = 200000;
    /** Pages kept by name, with the reason, when they were not stored. */
    private const LISTED = 10;

    public function __construct(private Configuration $configuration, private Settings $settings) {}

    public function register(): void
    {
        add_action(self::HOOK, [$this, 'warm'], 10, 2);
    }

    /**
     * Queue a warm-up in WP-Cron, so the administrator who cleared the cache is not
     * kept waiting for the requests.
     *
     * A full warm-up (the home page and main menu) is recorded for the status card
     * and replaces one still pending; a single page is warmed alongside, unrecorded.
     *
     * @param list<string>|null $urls Pages to preload, or null for the home page and
     *                                main menu.
     * @return int Number of pages queued; 0 when warming is off or nothing qualifies.
     */
    public function schedule(?array $urls = null): int
    {
        if (!$this->settings->get('warm')) {
            return 0;
        }
        $run = 0;
        if ($urls === null) {
            $urls = (array) apply_filters('cache_manager_for_cloudpanel_warm_urls', $this->keyPages());
            // WP-Cron drops a new event identical to one still pending, and a full
            // warm-up should replace an older one rather than run against the
            // previous URL list.
            wp_unschedule_hook(self::HOOK);
            $run = time();
        }
        $urls = $this->eligible($urls);
        if (!$urls || !BackgroundTask::queue(self::HOOK, [$urls, $run])) {
            return 0;
        }
        if ($run > 0) {
            update_option(self::LAST_OPTION, [
                'run' => $run, 'finished' => 0, 'total' => count($urls),
                self::STORED => 0, self::NOT_STORED => 0, self::UNCONFIRMED => 0, self::FAILED => 0, 'notes' => [],
            ], false);
        }
        return count($urls);
    }

    /**
     * WP-Cron callback: warm pages until the time budget is spent, then hand the
     * rest to the next run.
     *
     * @param list<string> $urls
     * @param int          $run  The recorded warm-up these pages belong to, or 0.
     */
    public function warm(array $urls, int $run = 0): void
    {
        $urls = $this->eligible($urls);
        $deadline = time() + self::TIME_BUDGET;
        $counts = [self::STORED => 0, self::NOT_STORED => 0, self::UNCONFIRMED => 0, self::FAILED => 0];
        $notes = [];
        $first = true;
        while ($urls && time() < $deadline) {
            if (!$first) {
                usleep(self::PAUSE_MICROSECONDS);
            }
            $first = false;
            [$status, $note] = $this->load(array_shift($urls));
            $counts[$status]++;
            if ($note !== '') {
                $notes[] = $note;
            }
        }
        if ($urls) {
            BackgroundTask::queue(self::HOOK, [$urls, $run]);
        }
        if ($run > 0) {
            $this->record($run, $counts, $notes, $urls === []);
        }
    }

    /**
     * The last full warm-up, finished or still running (finished is 0).
     *
     * @return array{run: int, finished: int, total: int, stored: int, not_stored: int, unconfirmed: int, failed: int, notes: list<string>}|null
     */
    public static function lastRun(): ?array
    {
        $run = get_option(self::LAST_OPTION);
        return is_array($run) && isset($run['run'], $run['finished'], $run['total'], $run[self::STORED]) ? $run : null;
    }

    /**
     * Load one page as a logged-out visitor and read whether the page cache kept it.
     *
     * @return array{0: string, 1: string} A status constant, and for a page not
     *         stored or not loaded, the page with the reason ('' otherwise).
     */
    private function load(string $url): array
    {
        // Blocking on purpose: a fire-and-forget request is closed before the page
        // is stored. No cookies are sent, so the response is the public copy.
        $response = wp_remote_get($url, [
            'timeout' => self::TIMEOUT,
            'redirection' => 0,
            'user-agent' => 'Cache Manager for CloudPanel warm-up',
            'headers' => ['Accept' => 'text/html'],
        ]);
        $page = (string) (wp_parse_url($url, PHP_URL_PATH) ?: '/');
        if (is_wp_error($response)) {
            /* translators: 1: page address, 2: error message */
            return [self::FAILED, sprintf(__('%1$s could not be loaded: %2$s', 'cache-manager-for-cloudpanel'), $page, $response->get_error_message())];
        }
        $code = (int) wp_remote_retrieve_response_code($response);
        if ($code >= 300 && $code <= 399) {
            /* translators: 1: page address, 2: where it redirects to */
            return [self::NOT_STORED, sprintf(__('%1$s redirects to %2$s', 'cache-manager-for-cloudpanel'), $page, (string) wp_remote_retrieve_header($response, 'location'))];
        }
        if ($code !== 200) {
            /* translators: 1: page address, 2: HTTP status code */
            return [self::FAILED, sprintf(__('%1$s answered with HTTP %2$d', 'cache-manager-for-cloudpanel'), $page, $code)];
        }
        return match ($this->configuration->server()?->kept($response)) {
            true => [self::STORED, ''],
            /* translators: %s: page address */
            false => [self::NOT_STORED, sprintf(__('%s was passed through without being stored (the page cache treats it as private)', 'cache-manager-for-cloudpanel'), $page)],
            // Every unconfirmed page has the same reason, so the count says it all.
            null => [self::UNCONFIRMED, ''],
        };
    }

    /**
     * Add one run's results to the recorded warm-up, unless a newer warm-up has
     * replaced it meanwhile.
     *
     * @param array<string, int> $counts
     * @param list<string>       $notes
     */
    private function record(int $run, array $counts, array $notes, bool $finished): void
    {
        $last = self::lastRun();
        if ($last === null || $last['run'] !== $run) {
            return;
        }
        foreach ($counts as $status => $count) {
            $last[$status] += $count;
        }
        $last['notes'] = array_slice(array_merge($last['notes'], $notes), 0, self::LISTED);
        $last['finished'] = $finished ? time() : 0;
        update_option(self::LAST_OPTION, $last, false);
    }

    /**
     * The home page plus the main menu. "primary" is the conventional location
     * name; themes that use another name get their first assigned menu.
     *
     * @return list<string>
     */
    private function keyPages(): array
    {
        $urls = [home_url('/')];
        $locations = array_filter(get_nav_menu_locations());
        $menu = $locations['primary'] ?? reset($locations);
        if ($menu) {
            foreach ((array) wp_get_nav_menu_items($menu) as $item) {
                // "_invalid" marks items whose page is no longer published.
                if (is_object($item) && empty($item->_invalid) && !empty($item->url)) {
                    $urls[] = (string) $item->url;
                }
            }
        }
        return $urls;
    }

    /**
     * Distinct http(s) URLs on this site's host, capped by the warming limit. URLs
     * with a query string are dropped because the page cache never stores them.
     * Repeated slashes in the path are collapsed ("//about/" to "/about/"), as
     * WordPress's own redirect does: a menu link typed that way would otherwise
     * load a redirect and leave the real page unwarmed.
     *
     * @return list<string>
     */
    private function eligible(array $urls): array
    {
        $origin = $this->configuration->origin();
        $host = $this->configuration->host();
        $keep = [];
        foreach ($urls as $url) {
            if (!is_string($url) || $url === '') {
                continue;
            }
            $url = explode('#', $url, 2)[0];
            if (str_starts_with($url, '/') && !str_starts_with($url, '//')) {
                $url = $origin . $url;
            }
            $parts = wp_parse_url($url);
            if (!is_array($parts) || !in_array($parts['scheme'] ?? '', ['http', 'https'], true) ||
                strtolower($parts['host'] ?? '') !== $host || isset($parts['query'])) {
                continue;
            }
            $path = (string) preg_replace('#/{2,}#', '/', (string) ($parts['path'] ?? '/'));
            $url = $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '') . ($path === '' ? '/' : $path);
            $keep[$url] = true;
        }
        return array_slice(array_keys($keep), 0, $this->settings->warmLimit());
    }
}
