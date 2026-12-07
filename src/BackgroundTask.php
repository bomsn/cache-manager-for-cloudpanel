<?php
namespace CacheManagerForCloudPanel;

/**
 * Work that runs in WP-Cron as soon as the current request ends: a warm-up, the
 * rest of one, or the next batch of a styling rebuild.
 */
final class BackgroundTask
{
    private static bool $spawnQueued = false;

    /**
     * Schedule $hook to run now, and start WP-Cron when this request ends.
     *
     * @return bool False when WP-Cron refused the event (eg; an identical one is
     *              already waiting).
     */
    public static function queue(string $hook, array $args = []): bool
    {
        if (wp_schedule_single_event(time(), $hook, $args) !== true) {
            return false;
        }
        if (!self::$spawnQueued) {
            self::$spawnQueued = true;
            // At shutdown: inside a WP-Cron run, its lock is released only when the
            // run ends, and spawn_cron() does nothing while it is held. A site that
            // runs WP-Cron from the system cron picks the event up on its next tick.
            add_action('shutdown', 'spawn_cron');
        }
        return true;
    }
}
