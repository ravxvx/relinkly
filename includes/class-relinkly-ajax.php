<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * AJAX endpoints for the admin screen.
 */
final class Relinkly_Ajax {

    public static function init() {
        add_action('wp_ajax_relinkly_run', [__CLASS__, 'run']);
        add_action('wp_ajax_relinkly_link', [__CLASS__, 'link']);
    }

    private static function guard() {
        check_ajax_referer('relinkly', 'nonce');
        if (!current_user_can(Relinkly_Plugin::cap())) {
            wp_send_json_error(['message' => __('You are not allowed to do this.', 'relinkly')], 403);
        }
    }

    /**
     * "Check now": one slice of work; the page calls it again until everything is done.
     */
    public static function run() {
        check_ajax_referer('relinkly', 'nonce');
        self::guard();
        $full = !empty($_POST['full']);
        if ($full) {
            Relinkly_Indexer::start_full();
            Relinkly_Links::mark_all_due();
        }
        $progress = Relinkly_Plugin::run(8);
        $state    = Relinkly_Indexer::state();
        $progress['posts'] = (int) ($state['posts'] ?? 0);
        wp_send_json_success($progress);
    }

    /**
     * One action on one link.
     */
    public static function link() {
        check_ajax_referer('relinkly', 'nonce');
        self::guard();
        $id   = isset($_POST['id']) ? absint($_POST['id']) : 0;
        $op   = isset($_POST['op']) ? sanitize_key(wp_unslash($_POST['op'])) : '';
        $link = $id ? Relinkly_Links::get($id) : null;
        if (!$link) {
            wp_send_json_error(['message' => __('This link no longer exists. Reload the page.', 'relinkly')]);
        }

        $result = self::apply($link, $op, isset($_POST['url']) ? trim(esc_url_raw(wp_unslash($_POST['url']))) : '');
        if (is_wp_error($result)) {
            wp_send_json_error(['message' => $result->get_error_message()]);
        }
        wp_send_json_success(['message' => $result]);
    }

    /**
     * Shared by AJAX and bulk actions.
     *
     * @param object $link Link row.
     * @param string $op   Operation.
     * @param string $url  New URL for "replace".
     * @return string|WP_Error Message.
     */
    public static function apply($link, $op, $url = '') {
        switch ($op) {
            case 'recheck':
                $status = Relinkly_Checker::check_and_store($link);
                if ('broken' === $status || 'broken' === $link->status) {
                    Relinkly_Links::refresh_broken_hashes();
                }
                $labels = Relinkly_Links::labels();
                /* translators: %s: link status, e.g. "Working". */
                return sprintf(__('Checked: %s', 'relinkly'), $labels[$status] ?? $status);

            case 'dismiss':
            case 'undismiss':
                Relinkly_Links::update((int) $link->id, ['dismissed' => 'dismiss' === $op ? 1 : 0]);
                Relinkly_Links::refresh_broken_hashes();
                return 'dismiss' === $op ? __('Dismissed.', 'relinkly') : __('Restored.', 'relinkly');

            case 'unlink':
                $r = Relinkly_Fixer::unlink($link);
                return self::fix_message($r);

            case 'fix_redirect':
                if (empty($link->final_url)) {
                    return new WP_Error('relinkly', __('There is no redirect target for this link.', 'relinkly'));
                }
                return self::fix_message(Relinkly_Fixer::replace($link, (string) $link->final_url));

            case 'suggest':
                $post = Relinkly_Fixer::suggest($link);
                if (!$post) {
                    return new WP_Error('relinkly', __('No matching page found.', 'relinkly'));
                }
                return self::fix_message(Relinkly_Fixer::replace($link, (string) get_permalink($post)));

            case 'replace':
                if (!self::valid_url($url)) {
                    return new WP_Error('relinkly', __('Enter a valid URL, for example https://example.com/page/ or /page/.', 'relinkly'));
                }
                return self::fix_message(Relinkly_Fixer::replace($link, $url));
        }
        return new WP_Error('relinkly', __('Unknown action.', 'relinkly'));
    }

    /**
     * Absolute http(s) URL with a host, or a site-relative path.
     */
    private static function valid_url($url) {
        if ('' === $url) {
            return false;
        }
        if ('/' === $url[0] && 0 !== strpos($url, '//')) {
            return true;
        }
        $parts = wp_parse_url($url);
        return !empty($parts['host']) && in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true);
    }

    private static function fix_message(array $r) {
        Relinkly_Links::refresh_broken_hashes();
        if ($r['changed'] < 1) {
            return new WP_Error('relinkly', __('Nothing was changed. The content may have been edited in the meantime; run a new scan.', 'relinkly'));
        }
        if ($r['skipped'] > 0) {
            /* translators: 1: number of places fixed, 2: number of places skipped. */
            return sprintf(__('Fixed in %1$d place(s), %2$d skipped (no permission, or a menu item cannot be unlinked).', 'relinkly'), $r['changed'], $r['skipped']);
        }
        /* translators: %d: number of posts or menu items changed. */
        return sprintf(_n('Fixed in %d place. A revision was saved.', 'Fixed in %d places. Revisions were saved.', $r['changed'], 'relinkly'), $r['changed']);
    }
}
