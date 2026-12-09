<?php
if (!defined('ABSPATH')) {
    exit;
}

if (!class_exists('WP_List_Table')) {
    require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * The links table.
 */
class Relinkly_List_Table extends WP_List_Table {

    private $view = 'broken';

    public function __construct() {
        parent::__construct([
            'singular' => 'link',
            'plural'   => 'links',
            'ajax'     => false,
        ]);
    }

    public static function current_view() {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- view filter only.
        $v = isset($_GET['status']) ? sanitize_key(wp_unslash($_GET['status'])) : '';
        if ('' === $v) {
            $c = Relinkly_Links::counts();
            return $c['broken'] > 0 ? 'broken' : 'all';
        }
        return in_array($v, array_merge(Relinkly_Links::STATUSES, ['all', 'dismissed']), true) ? $v : 'all';
    }

    public function get_columns() {
        return [
            'cb'      => '<input type="checkbox" />',
            'url'     => __('URL', 'relinkly'),
            'status'  => __('Status', 'relinkly'),
            'sources' => __('Used in', 'relinkly'),
            'checked' => __('Last checked', 'relinkly'),
        ];
    }

    protected function get_sortable_columns() {
        return [
            'url'     => ['url', false],
            'status'  => ['http_code', false],
            'checked' => ['last_checked', true],
        ];
    }

    protected function get_bulk_actions() {
        if ('dismissed' === $this->view) {
            return [
                'undismiss' => __('Restore', 'relinkly'),
                'recheck'   => __('Check again', 'relinkly'),
            ];
        }
        return [
            'recheck'      => __('Check again', 'relinkly'),
            'fix_redirect' => __('Update redirects to the final URL', 'relinkly'),
            'unlink'       => __('Remove link (keep text)', 'relinkly'),
            'dismiss'      => __('Dismiss', 'relinkly'),
        ];
    }

    protected function get_views() {
        $c     = Relinkly_Links::counts();
        $base  = admin_url('admin.php?page=relinkly');
        $views = [];
        $order = ['broken', 'redirect', 'suspect', 'unverifiable', 'ok', 'unchecked'];
        $label = Relinkly_Links::labels();
        $views['all'] = sprintf(
            '<a href="%1$s"%2$s>%3$s <span class="count">(%4$d)</span></a>',
            esc_url(add_query_arg('status', 'all', $base)),
            'all' === $this->view ? ' class="current" aria-current="page"' : '',
            esc_html__('All', 'relinkly'),
            (int) $c['total']
        );
        foreach ($order as $s) {
            $views[$s] = sprintf(
                '<a href="%1$s"%2$s>%3$s <span class="count">(%4$d)</span></a>',
                esc_url(add_query_arg('status', $s, $base)),
                $s === $this->view ? ' class="current" aria-current="page"' : '',
                esc_html($label[$s]),
                (int) $c[$s]
            );
        }
        $views['dismissed'] = sprintf(
            '<a href="%1$s"%2$s>%3$s <span class="count">(%4$d)</span></a>',
            esc_url(add_query_arg('status', 'dismissed', $base)),
            'dismissed' === $this->view ? ' class="current" aria-current="page"' : '',
            esc_html__('Dismissed', 'relinkly'),
            (int) $c['dismissed']
        );
        return $views;
    }

    protected function extra_tablenav($which) {
        if ('top' !== $which) {
            return;
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- filter only.
        $scope = isset($_GET['scope']) ? sanitize_key(wp_unslash($_GET['scope'])) : 'all';
        echo '<div class="alignleft actions">';
        echo '<label class="screen-reader-text" for="relinkly-scope">' . esc_html__('Filter by link type', 'relinkly') . '</label>';
        echo '<select name="scope" id="relinkly-scope">';
        foreach (['all' => __('Internal and external', 'relinkly'), 'internal' => __('Internal links', 'relinkly'), 'external' => __('External links', 'relinkly')] as $k => $v) {
            printf('<option value="%1$s"%2$s>%3$s</option>', esc_attr($k), selected($scope, $k, false), esc_html($v));
        }
        echo '</select>';
        submit_button(__('Filter', 'relinkly'), '', 'filter_action', false);
        echo '</div>';
    }

    public function prepare_items() {
        $this->view = self::current_view();
        $per_page   = $this->get_items_per_page('relinkly_per_page', 20);
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- list filters and sorting only.
        $args = [
            'status'    => in_array($this->view, Relinkly_Links::STATUSES, true) ? $this->view : '',
            'dismissed' => 'dismissed' === $this->view ? 1 : 0,
            'search'    => isset($_REQUEST['s']) ? sanitize_text_field(wp_unslash($_REQUEST['s'])) : '',
            'scope'     => isset($_REQUEST['scope']) ? sanitize_key(wp_unslash($_REQUEST['scope'])) : 'all',
            'orderby'   => isset($_GET['orderby']) ? sanitize_key(wp_unslash($_GET['orderby'])) : 'id',
            'order'     => isset($_GET['order']) ? sanitize_key(wp_unslash($_GET['order'])) : 'desc',
            'per_page'  => $per_page,
            'page'      => $this->get_pagenum(),
        ];
        // phpcs:enable
        list($rows, $total) = Relinkly_Links::query($args);
        $this->items        = $rows;
        $this->_column_headers = [$this->get_columns(), [], $this->get_sortable_columns(), 'url'];
        $this->set_pagination_args([
            'total_items' => $total,
            'per_page'    => $per_page,
            'total_pages' => (int) ceil($total / $per_page),
        ]);
    }

    public function no_items() {
        $c = Relinkly_Links::counts();
        if (0 === $c['total']) {
            esc_html_e('No links found yet. Click "Check now" to scan your content.', 'relinkly');
        } elseif ('broken' === $this->view) {
            esc_html_e('No broken links found. 🎉', 'relinkly');
        } else {
            esc_html_e('No links in this view.', 'relinkly');
        }
    }

    protected function column_cb($item) {
        return sprintf('<input type="checkbox" name="link[]" value="%d" />', (int) $item->id);
    }

    protected function column_url($item) {
        $out = sprintf(
            '<a class="relinkly-url" href="%1$s" target="_blank" rel="noopener noreferrer">%2$s</a>',
            esc_url($item->url),
            esc_html($item->url)
        );
        if (!empty($item->final_url)) {
            $out .= sprintf(
                '<div class="relinkly-final">&rarr; <a href="%1$s" target="_blank" rel="noopener noreferrer">%2$s</a></div>',
                esc_url($item->final_url),
                esc_html($item->final_url)
            );
        }
        if (!empty($item->error) && 'ok' !== $item->status && 'redirect' !== $item->status) {
            $out .= '<div class="relinkly-error">' . esc_html($item->error) . '</div>';
        }

        $suggest = null;
        if ('broken' === $item->status || 'suspect' === $item->status) {
            $suggest = Relinkly_Fixer::suggest($item);
            if ($suggest) {
                $out .= sprintf(
                    '<div class="relinkly-suggest">%1$s <a href="%2$s" target="_blank" rel="noopener noreferrer">%3$s</a></div>',
                    esc_html__('Suggested replacement:', 'relinkly'),
                    esc_url(get_permalink($suggest)),
                    esc_html(get_the_title($suggest))
                );
            }
        }

        $actions = [];
        $btn     = static function ($op, $label, $class = '') {
            return sprintf('<button type="button" class="button-link relinkly-op %1$s" data-op="%2$s">%3$s</button>', esc_attr($class), esc_attr($op), esc_html($label));
        };
        $actions['edit'] = $btn('edit', __('Edit URL', 'relinkly'));
        if (!empty($item->final_url) && 'redirect' === $item->status) {
            $actions['fix_redirect'] = $btn('fix_redirect', __('Use final URL', 'relinkly'));
        }
        if ($suggest) {
            $actions['suggest'] = $btn('suggest', __('Use suggestion', 'relinkly'));
        }
        $actions['unlink']  = $btn('unlink', __('Unlink', 'relinkly'), 'relinkly-danger');
        $actions['recheck'] = $btn('recheck', __('Check again', 'relinkly'));
        if (!empty($item->dismissed)) {
            $actions['undismiss'] = $btn('undismiss', __('Restore', 'relinkly'));
        } else {
            $actions['dismiss'] = $btn('dismiss', __('Dismiss', 'relinkly'));
        }

        $form = sprintf(
            '<div class="relinkly-edit" hidden><label class="screen-reader-text" for="relinkly-new-%1$d">%2$s</label><input type="url" class="regular-text" id="relinkly-new-%1$d" value="%3$s" /> <button type="button" class="button button-primary relinkly-save">%4$s</button> <button type="button" class="button relinkly-cancel">%5$s</button></div>',
            (int) $item->id,
            esc_html__('New URL', 'relinkly'),
            esc_attr(!empty($item->final_url) ? $item->final_url : $item->url),
            esc_html__('Replace everywhere', 'relinkly'),
            esc_html__('Cancel', 'relinkly')
        );

        return '<div class="relinkly-row" data-id="' . (int) $item->id . '">' . $out . $this->row_actions($actions) . $form . '<div class="relinkly-msg" role="status"></div></div>';
    }

    protected function column_status($item) {
        $labels = Relinkly_Links::labels();
        $out    = sprintf('<span class="relinkly-badge relinkly-%1$s">%2$s</span>', esc_attr($item->status), esc_html($labels[$item->status] ?? $item->status));
        if ((int) $item->http_code > 0) {
            $out .= ' <code>' . (int) $item->http_code . '</code>';
        }
        if ('suspect' === $item->status) {
            $out .= '<div class="relinkly-note">' . esc_html__('Failed once. Checked again shortly before it is marked broken.', 'relinkly') . '</div>';
        }
        // Only worth mentioning when the other site is slow.
        if ((int) $item->response_ms >= 2000 && 'unchecked' !== $item->status) {
            /* translators: %s: response time in seconds. */
            $out .= '<div class="relinkly-note">' . esc_html(sprintf(__('%s s', 'relinkly'), number_format_i18n($item->response_ms / 1000, 1))) . '</div>';
        }
        return $out;
    }

    protected function column_sources($item) {
        $instances = Relinkly_Links::instances((int) $item->id);
        $total     = count($instances);
        $out       = '<ul class="relinkly-sources">';
        foreach (array_slice($instances, 0, 3) as $inst) {
            if ('menu' === $inst->source_type) {
                $title = __('Navigation menu', 'relinkly');
                $edit  = admin_url('nav-menus.php');
            } else {
                $title = get_the_title((int) $inst->source_id);
                $title = '' === $title ? __('(no title)', 'relinkly') : $title;
                $edit  = get_edit_post_link((int) $inst->source_id, 'raw');
            }
            $kind = 'img' === $inst->element ? __('Image', 'relinkly') : ('menu' === $inst->element ? __('Menu item', 'relinkly') : __('Link', 'relinkly'));
            $out .= '<li>';
            $out .= $edit ? sprintf('<a href="%1$s">%2$s</a>', esc_url($edit), esc_html($title)) : esc_html($title);
            $out .= ' <span class="relinkly-kind">' . esc_html($kind) . '</span>';
            if ('' !== $inst->anchor) {
                $out .= '<div class="relinkly-anchor">&ldquo;' . esc_html(wp_html_excerpt($inst->anchor, 80, '…')) . '&rdquo;</div>';
            }
            $out .= '</li>';
        }
        $out .= '</ul>';
        if ($total > 3) {
            /* translators: %d: number of other places. */
            $out .= '<div class="relinkly-note">' . esc_html(sprintf(__('and %d more', 'relinkly'), $total - 3)) . '</div>';
        }
        return $out;
    }

    protected function column_checked($item) {
        if (empty($item->last_checked)) {
            return '&mdash;';
        }
        $ts = strtotime($item->last_checked . ' UTC');
        /* translators: %s: time difference, e.g. "5 mins". */
        return esc_html(sprintf(__('%s ago', 'relinkly'), human_time_diff($ts, time())));
    }
}
