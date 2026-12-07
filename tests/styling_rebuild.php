<?php
/**
 * Integration checks for the Elementor styling rebuild, on a real WordPress site.
 *
 * Usage, on a local or development site where Elementor and this plugin are active:
 *   wp eval-file wp-content/plugins/cache-manager-for-cloudpanel/tests/styling_rebuild.php --user=<administrator>
 *
 * It creates three published Elementor test pages, runs the rebuild's batches in
 * this process, and removes everything it created afterwards. It calls Elementor's
 * own clear, so Elementor's generated CSS for the whole site is deleted and built
 * again: run it only on a site where that is harmless.
 */

use CacheManagerForCloudPanel as P;

if (!in_array(wp_get_environment_type(), ['local', 'development'], true) || !did_action('elementor/loaded') || !class_exists(P\StylingRebuild::class)) {
    WP_CLI::error('Run on a local or development site with Elementor and Cache Manager for CloudPanel active.');
}

$failures = 0;
$check = static function (bool $condition, string $label) use (&$failures): void {
    if (!$condition) {
        $failures++;
    }
    echo ($condition ? 'ok   ' : 'FAIL ') . $label . PHP_EOL;
};
$private = static function (object|string $target, string $method, ...$args) {
    $reflection = new ReflectionMethod($target, $method);
    $reflection->setAccessible(true);
    return $reflection->invokeArgs(is_object($target) ? $target : null, $args);
};

global $wpdb;
$tableExisted = (bool) $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->prefix . P\InvalidationQueue::TABLE));
P\InvalidationQueue::install();

$configuration = new P\Configuration();
$queue = new P\InvalidationQueue($configuration);
$warmer = new P\CacheWarmer($configuration, new P\Settings());
$styling = new P\ElementorStyling();
$rebuild = new P\StylingRebuild($styling, $queue, $warmer);
$job = static fn (): ?array => (($raw = $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", P\StylingRebuild::JOB_OPTION))) === null ? null : maybe_unserialize($raw));
$finish = static function () use ($rebuild, $job): int {
    $rounds = 0;
    while ($job() !== null && $rounds < 50) {
        $rebuild->run();
        $rounds++;
    }
    return $rounds;
};
$css = static fn (int $id): array => (array) get_post_meta($id, '_elementor_css', true);
// save() takes the job by reference, as a batch keeps its own copy up to date.
$save = static function (array $job): bool {
    $method = new ReflectionMethod(P\StylingRebuild::class, 'save');
    $method->setAccessible(true);
    $args = [&$job];
    return $method->invokeArgs(null, $args);
};

// Three pages, each with a heading in its own colour, so each has styling to build.
$pages = [];
foreach (['#123456', '#654321', '#abcdef'] as $index => $colour) {
    $id = wp_insert_post(['post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'CMCP styling test ' . $index]);
    update_post_meta($id, '_elementor_edit_mode', 'builder');
    update_post_meta($id, '_elementor_version', ELEMENTOR_VERSION);
    update_post_meta($id, '_elementor_data', wp_slash(wp_json_encode([[
        'id' => 's' . $index . 'aaaaa', 'elType' => 'section', 'settings' => [], 'elements' => [[
            'id' => 'c' . $index . 'aaaaa', 'elType' => 'column', 'settings' => ['_column_size' => 100], 'elements' => [[
                'id' => 'w' . $index . 'aaaaa', 'elType' => 'widget', 'widgetType' => 'heading', 'elements' => [],
                'settings' => ['title' => 'Styled ' . $index, 'title_color' => $colour],
            ]],
        ]],
    ]])));
    $pages[] = $id;
}

try {
    echo PHP_EOL . '== Building in place ("Regenerate Elementor CSS")' . PHP_EOL;
    $check(array_intersect($pages, $styling->documents()) === $pages, 'the published Elementor pages are in the list to build');
    $started = time();
    $total = $rebuild->start(false);
    $check($total >= 3 && $job() !== null && !$rebuild->holding(), 'the rebuild starts and, building in place, does not hold the page cache');
    $check((bool) wp_next_scheduled(P\StylingRebuild::HOOK), 'the first batch is scheduled in WP-Cron');
    $rounds = $finish();
    $check($job() === null, "the batches finish ($rounds rounds)");
    $built = array_filter($pages, static fn (int $id): bool => in_array($css($id)['status'] ?? '', ['file', 'inline'], true) && ($css($id)['time'] ?? 0) >= $started);
    $check(count($built) === 3, 'every test page has freshly built styling');
    $last = get_option(P\StylingRebuild::LAST_OPTION);
    $check(($last['built'] ?? -1) === $total && ($last['problems'] ?? null) === [] && ($last['cleared'] ?? false) === true,
        'the record says every page was built, with no problems, and the page cache was cleared');
    $progress = $rebuild->progress();
    $check($progress !== null && !$progress['running'] && $progress['built'] === $total && $progress['finished'] > 0, 'the status card reads the last rebuild');

    echo PHP_EOL . '== After Elementor deletes its styling (its tools, a plugin switched on or off)' . PHP_EOL;
    \Elementor\Plugin::$instance->files_manager->clear_cache();
    $check(($css($pages[0])['status'] ?? '') === '', "Elementor's clear removed the styling");
    $current = $job();
    $check($current !== null && $current['after_clear'] === true && $rebuild->holding(),
        "the plugin heard Elementor's clear, started the rebuild and holds the page cache until it is done");
    $finish();
    $check($job() === null && !$rebuild->holding() && count(array_filter($pages, static fn (int $id): bool => ($css($id)['status'] ?? '') !== '')) === 3,
        'once every page is built again, the hold is lifted');

    echo PHP_EOL . '== One job at a time' . PHP_EOL;
    $rebuild->start(false);
    $old = $job();
    $rebuild->start(true);
    $new = $job();
    $check($new['id'] !== $old['id'], 'starting again replaces the job in progress');
    $check($save($old) === false && $job()['id'] === $new['id'], 'the replaced job can no longer be written back');
    $saved = $job();
    $check($save($saved) === true && $save($job()) === true,
        'two saves in the same second both land (each changes the row)');
    $stale = $job();
    $stale['updated'] = time() - 1000;
    $wpdb->update($wpdb->options, ['option_value' => maybe_serialize($stale)], ['option_name' => P\StylingRebuild::JOB_OPTION]);
    $check(!$rebuild->holding(), 'a hold without progress for 15 minutes is lifted, so the page cache is never left off');

    echo PHP_EOL . '== A page that stops the server is retried once, then skipped' . PHP_EOL;
    $stuck = $job();
    $stuck['current'] = [$pages[0], $pages[1]];
    $recovered = $private(P\StylingRebuild::class, 'recover', $stuck);
    $check($recovered['retry'] === [$pages[0], $pages[1]] && $recovered['current'] === [] && $recovered['problems'] === [],
        'documents of a batch that died are retried, one at a time');
    $recovered['current'] = [array_shift($recovered['retry'])];
    $again = $private(P\StylingRebuild::class, 'recover', $recovered);
    $check(count($again['problems']) === 1 && str_contains($again['problems'][0], 'stopped the server twice') && $again['retry'] === [$pages[1]],
        'a document that stops a request twice is skipped and reported');
    $finish();

    echo PHP_EOL . '== The lock' . PHP_EOL;
    $other = new P\StylingRebuild($styling, $queue, $warmer);
    $check($private($rebuild, 'lock') === true && $private($other, 'lock') === false, 'one batch holds the lock; a second is refused');
    $wpdb->update($wpdb->options, ['option_value' => (time() - 500) . '|deadbatch'], ['option_name' => P\StylingRebuild::LOCK_OPTION]);
    $check($private($other, 'lock') === true && $private($rebuild, 'keepLock') === false,
        'a lock silent for too long is taken over, and the batch that lost it stops at its next round');
    $private($rebuild, 'unlock');
    $check($wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name = %s", P\StylingRebuild::LOCK_OPTION)) === '1',
        "a batch never releases another batch's lock");
    $private($other, 'unlock');

    echo PHP_EOL . '== A stalled job is started again from the dashboard' . PHP_EOL;
    $rebuild->start(false);
    wp_clear_scheduled_hook(P\StylingRebuild::HOOK);
    $stalled = $job();
    $stalled['updated'] = time() - 600;
    $wpdb->update($wpdb->options, ['option_value' => maybe_serialize($stalled)], ['option_name' => P\StylingRebuild::JOB_OPTION]);
    $rebuild->resume();
    $check((bool) wp_next_scheduled(P\StylingRebuild::HOOK), 'an administrator opening the dashboard schedules the stalled job again');
    $finish();

    echo PHP_EOL . '== Deactivation' . PHP_EOL;
    P\StylingRebuild::stop();
    \Elementor\Plugin::$instance->files_manager->clear_cache();
    $check($job() === null, "Elementor's clear while the plugin is being deactivated starts nothing");
} finally {
    // Leave the site as it was: build the styling the clears above removed, then
    // remove the test pages, the plugin's records and the queue table if new.
    foreach ($styling->documents() as $id) {
        $styling->rebuild($id);
    }
    foreach ($pages as $id) {
        wp_delete_post($id, true);
    }
    P\StylingRebuild::cancel();
    foreach ([P\StylingRebuild::LAST_OPTION, P\CacheWarmer::LAST_OPTION] as $option) {
        delete_option($option);
    }
    foreach ([P\StylingRebuild::HOOK, P\CacheWarmer::HOOK] as $hook) {
        wp_unschedule_hook($hook);
    }
    if (!$tableExisted) {
        $wpdb->query('DROP TABLE IF EXISTS ' . $wpdb->prefix . P\InvalidationQueue::TABLE);
    }
    // The batches asked WP-Cron to start when this process ends; nothing here needs it.
    remove_action('shutdown', 'spawn_cron');
}

echo PHP_EOL . ($failures === 0 ? 'All checks passed.' : $failures . ' check(s) failed.') . PHP_EOL;
if ($failures > 0) {
    WP_CLI::halt(1);
}
