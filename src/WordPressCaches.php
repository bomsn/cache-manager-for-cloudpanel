<?php
namespace CacheManagerForCloudPanel;

/**
 * Caches WordPress and its plugins keep for themselves: expired transients and,
 * when Elementor is active, its generated styling.
 */
final class WordPressCaches implements Layer
{
    public function __construct(private ElementorStyling $styling, private StylingRebuild $rebuild) {}

    public function label(): string
    {
        return __('WordPress', 'cache-manager-for-cloudpanel');
    }

    public function icon(): string
    {
        return 'brush';
    }

    public function actions(): array
    {
        $actions = ['transients' => __('Clean expired transients', 'cache-manager-for-cloudpanel')];
        if ($this->styling->active()) {
            $actions['elementor-css'] = __('Regenerate Elementor CSS', 'cache-manager-for-cloudpanel');
        }
        return $actions;
    }

    public function perform(string $action): Result
    {
        return match ($action) {
            'transients' => $this->cleanTransients(),
            'elementor-css' => $this->regenerateElementorCss(),
        };
    }

    public function unavailable(): string
    {
        return '';
    }

    public function clear(): Result
    {
        $results = array_map([$this, 'perform'], array_keys($this->actions()));
        $messages = implode(' ', array_map(static fn (Result $result): string => $result->message, $results));
        foreach ($results as $result) {
            if ($result->status === Result::ERROR) {
                return Result::error($messages);
            }
        }
        return Result::success($messages);
    }

    public function status(): array
    {
        $cleans = [__('Expired transients', 'cache-manager-for-cloudpanel')];
        if ($this->styling->active()) {
            $cleans[] = __('Elementor CSS', 'cache-manager-for-cloudpanel');
        }
        $status = [
            'state' => __('Available', 'cache-manager-for-cloudpanel'),
            'tone' => 'good',
            'details' => [__('Cleans', 'cache-manager-for-cloudpanel') => implode(', ', $cleans)],
        ];
        $progress = $this->styling->active() ? $this->rebuild->progress() : null;
        if ($progress === null) {
            return $status;
        }
        $status['meter'] = $progress['running']
            ? [
                'label' => __('Elementor CSS', 'cache-manager-for-cloudpanel'),
                'value' => $progress['done'],
                'max' => $progress['total'],
                /* translators: 1: pages built, 2: all pages */
                'text' => sprintf(__('Rebuilding: %1$d of %2$d pages', 'cache-manager-for-cloudpanel'), $progress['done'], $progress['total']),
            ]
            : [
                'label' => __('Last Elementor CSS rebuild', 'cache-manager-for-cloudpanel'),
                'value' => $progress['built'],
                'max' => $progress['total'],
                /* translators: 1: pages built, 2: all pages, 3: time since, e.g. "5 mins ago" */
                'text' => sprintf(__('%1$d of %2$d pages, %3$s', 'cache-manager-for-cloudpanel'), $progress['built'], $progress['total'], CacheLayers::ago($progress['finished'])),
            ];
        if ($progress['problems']) {
            $more = count($progress['problems']) - 1;
            $status['state'] = __('Needs attention', 'cache-manager-for-cloudpanel');
            $status['tone'] = 'warning';
            $status['details'] = [__('Problem', 'cache-manager-for-cloudpanel') => $progress['problems'][0] . ($more > 0
                /* translators: %d: number of further problems */
                ? ' ' . sprintf(_n('(and %d more)', '(and %d more)', $more, 'cache-manager-for-cloudpanel'), $more)
                : '')] + $status['details'];
        }
        return $status;
    }

    private function cleanTransients(): Result
    {
        // Forced to the database as well: transients written before a persistent
        // object cache was enabled stay there and are never expired by it.
        delete_expired_transients(true);
        return Result::success(__('Removed expired transients.', 'cache-manager-for-cloudpanel'));
    }

    /**
     * Built again in place, in the background: pages keep their current styling
     * until the new one replaces it, so no page is served, or stored, without it.
     */
    private function regenerateElementorCss(): Result
    {
        $pages = $this->rebuild->start(false);
        if ($pages === 0) {
            return Result::skipped(__('Elementor is not active, or has no pages to build.', 'cache-manager-for-cloudpanel'));
        }
        return Result::success(sprintf(
            /* translators: %d: number of pages */
            _n(
                'Rebuilding the Elementor CSS of %d page in the background. It keeps its current styling until then; the page cache is cleared and the key pages are preloaded once it is done.',
                'Rebuilding the Elementor CSS of %d pages in the background. They keep their current styling until then; the page cache is cleared and the key pages are preloaded once it is done.',
                $pages,
                'cache-manager-for-cloudpanel'
            ),
            $pages
        ));
    }
}
