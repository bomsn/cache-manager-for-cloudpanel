<?php
/**
 * Plugin Name: Cache Manager for CloudPanel
 * Description: Clears the Varnish page cache (CloudPanel's own or the CloudPanel Companion's) whenever you edit content, and gives one place to clear the page cache, Cloudflare and the object cache on CloudPanel sites.
 * Version: 0.6.0
 * Author: Ali Khallad
 * Update URI: https://github.com/bomsn/cache-manager-for-cloudpanel
 * Requires at least: 6.2
 * Requires PHP: 8.1
 * License: GPL-2.0-or-later
 * Text Domain: cache-manager-for-cloudpanel
 */

namespace CacheManagerForCloudPanel;

if (!defined('ABSPATH')) {
    exit;
}

const VERSION = '0.6.0';
const PLUGIN_FILE = __FILE__;

spl_autoload_register(static function (string $class): void {
    $prefix = __NAMESPACE__ . '\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }
    $name = substr($class, strlen($prefix));
    if (preg_match('/^[A-Za-z]+$/', $name)) {
        $file = __DIR__ . '/src/' . $name . '.php';
        if (is_file($file)) {
            require_once $file;
        }
    }
});

/**
 * Wires the plugin up once per request: on plugins_loaded, or earlier on the request
 * that activates it, where plugins_loaded has already run. Elementor deletes its
 * styling on "activated_plugin", right after activation, and the plugin must be
 * listening by then to rebuild it.
 */
function boot(): void
{
    static $booted = false;
    if ($booted) {
        return;
    }
    $booted = true;

    $configuration = new Configuration();
    $queue = new InvalidationQueue($configuration);
    (new ContentInvalidation($queue))->register();

    $settings = new Settings();
    $warmer = new CacheWarmer($configuration, $settings);
    $warmer->register();
    $styling = new ElementorStyling();
    $rebuild = new StylingRebuild($styling, $queue, $warmer);
    $rebuild->register();
    (new PublicPage($configuration, $rebuild))->register();

    $pageCache = new PageCache($configuration, $queue, $warmer);
    $layers = new CacheLayers($configuration, $settings, $pageCache, new Cloudflare($configuration, $settings),
        new ObjectCache(), new WordPressCaches($styling, $rebuild));
    (new Actions($layers, $configuration))->register();
    (new Notices())->register();
    (new ChangeNotice($pageCache))->register();
    (new AdminBar($layers, $pageCache))->register();
    if (is_admin()) {
        (new SettingsPage($layers, $settings))->register();
    }
    if (defined('WP_CLI') && WP_CLI) {
        \WP_CLI::add_command('cloudpanel-cache', new Command($layers));
    }
    add_action(InvalidationQueue::RETRY_HOOK, [$queue, 'drain']);
    add_action('shutdown', [$queue, 'drain'], PHP_INT_MAX);
}

register_activation_hook(__FILE__, static function (): void {
    InvalidationQueue::install();
    boot();
});
register_deactivation_hook(__FILE__, static function (): void {
    $configuration = new Configuration();
    if ($configuration->switchedOn()) {
        if (!$configuration->enabled()) {
            wp_die(esc_html__('Cache integration cannot be safely deactivated with invalid settings. Restore its configuration or have the server operator bypass the page cache first.', 'cache-manager-for-cloudpanel'));
        }
        // Keep the plugin and its retry handler active if the server has not
        // acknowledged invalidation. Otherwise old public HTML could outlive it.
        if (!(new InvalidationQueue($configuration))->clearNow()) {
            wp_die(esc_html__('The page cache could not be cleared, so the plugin remains active. Retry after the cache service recovers, or ask the server operator to bypass it first.', 'cache-manager-for-cloudpanel'));
        }
    }
    // wp_unschedule_hook() removes every event of a hook, whatever its arguments
    // (a warm-up carries its pages); wp_clear_scheduled_hook() only those without.
    wp_unschedule_hook(InvalidationQueue::RETRY_HOOK);
    wp_unschedule_hook(CacheWarmer::HOOK);
    // Elementor deletes its styling on "deactivated_plugin", after this hook; a
    // rebuild started then would belong to a plugin that no longer runs.
    StylingRebuild::stop();
    StylingRebuild::cancel();
    wp_unschedule_hook(StylingRebuild::HOOK);
});

add_action('plugins_loaded', __NAMESPACE__ . '\boot');
