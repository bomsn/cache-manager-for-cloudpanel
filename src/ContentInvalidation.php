<?php
namespace CacheManagerForCloudPanel;

final class ContentInvalidation
{
    /**
     * Site-wide changes that invalidate the whole page cache. ChangeNotice reads
     * this list to tell administrators when a plugin or theme change already did.
     */
    public const SITE_CHANGE_HOOKS = ['wp_update_nav_menu', 'switch_theme', 'customize_save_after', 'upgrader_process_complete',
        'activated_plugin', 'deactivated_plugin'];

    /**
     * Post metadata that is not content: the editor's lock and last editor, and the
     * caches Elementor derives from content (its generated styling, element cache
     * and page assets), written on page views and when StylingRebuild builds the
     * styling. A content change that alters them is saved with the post itself,
     * which clears the page cache.
     */
    private const IGNORED_METADATA = ['_edit_lock', '_edit_last', '_elementor_css', '_elementor_element_cache', '_elementor_page_assets'];

    public function __construct(private InvalidationQueue $queue) {}

    public function register(): void
    {
        add_action('wp_after_insert_post', [$this, 'post'], 20, 2);
        add_action('deleted_post', [$this, 'post'], 20, 2);
        add_action('set_object_terms', [$this, 'terms'], 20, 1);
        add_action('deleted_term_relationships', [$this, 'terms'], 20, 1);
        foreach (['added_post_meta', 'updated_post_meta', 'deleted_post_meta'] as $hook) {
            add_action($hook, [$this, 'metadata'], 20, 3);
        }
        // Term meta (a category's icon or description) appears on listing pages, and
        // saving it fires no term hook of its own.
        foreach (['added_term_meta', 'updated_term_meta', 'deleted_term_meta'] as $hook) {
            add_action($hook, [$this, 'termMetadata'], 20, 0);
        }
        add_action('updated_option', [$this, 'option'], 20, 1);
        foreach (['created_term', 'edited_term', 'delete_term'] as $hook) {
            add_action($hook, [$this, 'all'], 20, 0);
        }
        foreach (['woocommerce_product_set_stock', 'woocommerce_variation_set_stock',
                  'woocommerce_update_product', 'woocommerce_update_product_variation',
                  'woocommerce_product_set_stock_status', 'woocommerce_variation_set_stock_status'] as $hook) {
            add_action($hook, [$this, 'all'], 20, 0);
        }
        foreach (self::SITE_CHANGE_HOOKS as $hook) {
            add_action($hook, [$this, 'all'], 20, 0);
        }
        // Public action for site code whose changes this plugin cannot detect itself
        // (option pages, recommendation settings, data in custom tables):
        // do_action('cache_manager_for_cloudpanel_purge');
        add_action('cache_manager_for_cloudpanel_purge', [$this, 'all'], 10, 0);
    }

    public function post(int $id, \WP_Post $post): void
    {
        if (in_array($post->post_type, ['revision', 'shop_order', 'shop_order_refund'], true)) {
            return;
        }
        // Archives, listings and recommendations can show any post, so a post
        // change clears the whole site rather than guessing which pages show it.
        $this->all();
    }

    public function terms(int $id): void
    {
        $post = get_post($id);
        if ($post instanceof \WP_Post) {
            $this->post($id, $post);
        }
    }

    public function metadata($metadataIds, int $id, string $key): void
    {
        if (in_array($key, self::IGNORED_METADATA, true) || self::pageView()) {
            return;
        }
        $this->terms($id);
    }

    public function termMetadata(): void
    {
        if (!self::pageView()) {
            $this->all();
        }
    }

    /**
     * A visitor reading the site never changes content, but view counters and similar
     * trackers write metadata on every page view and on the cart refresh that follows
     * it; clearing on those would empty the cache with each visit. Edits are sent
     * (POST), or come from an admin screen, a scheduled task or the command line.
     * Product saves and stock changes also have their own hooks.
     */
    private static function pageView(): bool
    {
        return in_array($_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD'], true)
            && !wp_doing_cron() && !(is_admin() && !wp_doing_ajax());
    }

    public function option(string $name): void
    {
        if (str_starts_with($name, 'widget_') || str_starts_with($name, 'theme_mods_') ||
            in_array($name, ['sidebars_widgets', 'blogname', 'blogdescription', 'permalink_structure',
                'page_on_front', 'page_for_posts', 'show_on_front', 'woocommerce_shop_page_id',
                'woocommerce_hide_out_of_stock_items', 'woocommerce_tax_display_shop'], true)) {
            $this->all();
        }
    }

    public function all(): void
    {
        $this->queue->enqueue();
    }
}
