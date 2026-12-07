<?php
namespace CacheManagerForCloudPanel;

/**
 * Elementor's generated styling: the CSS it builds for its site kit and for every
 * page built with it, kept per post (as a file or inside the page, depending on
 * Elementor's CSS print method).
 *
 * Only this class talks to Elementor, so a change in Elementor's API is one edit here.
 */
final class ElementorStyling
{
    /** Elementor's hook after it deletes all generated styling (its tools, plugin changes, updates). */
    public const CLEARED_HOOK = 'elementor/core/files/clear_cache';

    public function active(): bool
    {
        return did_action('elementor/loaded') && class_exists('\Elementor\Plugin') &&
            isset(\Elementor\Plugin::$instance->files_manager) && class_exists('\Elementor\Core\Files\CSS\Post');
    }

    /**
     * Every document whose styling to build: the site kit first (colours and fonts
     * every page uses), then templates (headers, footers and other parts shown on
     * many pages), landing pages and pages, then the rest.
     *
     * @return list<int>
     */
    public function documents(): array
    {
        global $wpdb;
        $ids = array_map('intval', (array) $wpdb->get_col(
            "SELECT p.ID FROM {$wpdb->posts} p
            INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = '_elementor_edit_mode' AND m.meta_value = 'builder'
            WHERE p.post_status = 'publish'
            ORDER BY FIELD(p.post_type, 'page', 'e-landing-page', 'elementor_library') DESC, p.ID ASC"
        ));
        // The kit option can name a post that no longer exists (an import, a reset).
        $kit = (int) get_option('elementor_active_kit');
        return $kit > 0 && get_post_status($kit) === 'publish' ? array_values(array_unique(array_merge([$kit], $ids))) : $ids;
    }

    /**
     * Build one document's styling on the server, as Elementor does on a page view,
     * replacing what is stored. Styling that already exists stays in place until
     * the new one is written, so a page never goes without it.
     *
     * @return string '' when built; otherwise what went wrong.
     */
    public function rebuild(int $id): string
    {
        try {
            \Elementor\Core\Files\CSS\Post::create($id)->update();
            return '';
        } catch (\Throwable $error) {
            return sprintf(
                /* translators: 1: page title, 2: post ID, 3: error message */
                __('The styling of "%1$s" (#%2$d) could not be built: %3$s', 'cache-manager-for-cloudpanel'),
                get_the_title($id),
                $id,
                $error->getMessage()
            );
        }
    }
}
