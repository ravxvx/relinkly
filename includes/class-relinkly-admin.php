<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Admin screen: links, settings, fix history.
 */
final class Relinkly_Admin {

    private static $hook = '';

    public static function init() {
        add_action('admin_menu', [__CLASS__, 'menu']);
        add_action('admin_enqueue_scripts', [__CLASS__, 'assets']);
        add_action('admin_post_relinkly_save_settings', [__CLASS__, 'save_settings']);
        add_action('admin_post_relinkly_export', [__CLASS__, 'export_csv']);
        add_filter('plugin_action_links_' . plugin_basename(RELINKLY_FILE), [__CLASS__, 'action_links']);
        add_filter('set-screen-option', [__CLASS__, 'set_screen_option'], 10, 3);
    }

    public static function action_links($links) {
        array_unshift($links, '<a href="' . esc_url(admin_url('admin.php?page=relinkly')) . '">' . esc_html__('Broken links', 'relinkly') . '</a>');
        return $links;
    }

    public static function set_screen_option($status, $option, $value) {
        return 'relinkly_per_page' === $option ? min(200, max(5, (int) $value)) : $status;
    }

    public static function menu() {
        $broken = (int) Relinkly_Links::counts()['broken'];
        $badge  = $broken ? ' <span class="awaiting-mod"><span class="pending-count">' . number_format_i18n($broken) . '</span></span>' : '';
        self::$hook = add_menu_page(
            __('Broken links', 'relinkly'),
            __('Relinkly', 'relinkly') . $badge,
            Relinkly_Plugin::cap(),
            'relinkly',
            [__CLASS__, 'page'],
            'dashicons-admin-links',
            81
        );
        add_action('load-' . self::$hook, [__CLASS__, 'load']);
    }

    public static function assets($hook) {
        if ($hook !== self::$hook) {
            return;
        }
        wp_enqueue_style('relinkly-admin', RELINKLY_URL . 'assets/admin.css', [], RELINKLY_VERSION);
        wp_enqueue_script('relinkly-admin', RELINKLY_URL . 'assets/admin.js', [], RELINKLY_VERSION, true);
        wp_localize_script('relinkly-admin', 'relinklyAdmin', [
            'ajax'  => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce('relinkly'),
            'i18n'  => [
                'working'       => __('Working…', 'relinkly'),
                'checking'      => __('Checking links…', 'relinkly'),
                'indexing'      => __('Reading your content…', 'relinkly'),
                /* translators: %d: number of links left to check. */
                'left'          => __('%d links left to check', 'relinkly'),
                'done'          => __('Done. Reloading…', 'relinkly'),
                'error'         => __('Something went wrong. Please try again.', 'relinkly'),
                'confirmUnlink' => __('Remove this link from every post that uses it? The text stays; a revision is saved so you can restore it.', 'relinkly'),
                'confirmFull'   => __('Re-read all content and check every link again? This runs in the background and may take a while on large sites.', 'relinkly'),
            ],
        ]);
    }

    /**
     * Screen options and bulk actions (before output, so we can redirect).
     */
    public static function load() {
        add_screen_option('per_page', [
            'label'   => __('Links per page', 'relinkly'),
            'default' => 20,
            'option'  => 'relinkly_per_page',
        ]);

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- nonce checked below when an action is present.
        $action = isset($_REQUEST['action']) ? sanitize_key(wp_unslash($_REQUEST['action'])) : '';
        if ('-1' === $action || '' === $action) {
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- as above.
            $action = isset($_REQUEST['action2']) ? sanitize_key(wp_unslash($_REQUEST['action2'])) : '';
        }
        if (!in_array($action, ['recheck', 'dismiss', 'undismiss', 'unlink', 'fix_redirect'], true)) {
            return;
        }
        check_admin_referer('bulk-links');
        if (!current_user_can(Relinkly_Plugin::cap())) {
            wp_die(esc_html__('You are not allowed to do this.', 'relinkly'));
        }
        $ids  = isset($_REQUEST['link']) ? array_map('absint', (array) wp_unslash($_REQUEST['link'])) : [];
        $done = 0;
        $fail = 0;
        $time = microtime(true) + 25;
        foreach (array_slice($ids, 0, 100) as $id) {
            if (microtime(true) > $time) {
                break;
            }
            $link = Relinkly_Links::get($id);
            if (!$link) {
                continue;
            }
            if ('fix_redirect' === $action && empty($link->final_url)) {
                ++$fail;
                continue;
            }
            $r = Relinkly_Ajax::apply($link, $action);
            is_wp_error($r) ? ++$fail : ++$done;
        }
        $back = remove_query_arg(['action', 'action2', 'link', '_wpnonce', '_wp_http_referer'], wp_get_referer() ? wp_get_referer() : admin_url('admin.php?page=relinkly'));
        wp_safe_redirect(add_query_arg(['relinkly_done' => $done, 'relinkly_fail' => $fail], $back));
        exit;
    }

    private static function tab() {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- navigation only.
        $tab = isset($_GET['tab']) ? sanitize_key(wp_unslash($_GET['tab'])) : 'links';
        return in_array($tab, ['links', 'settings', 'history'], true) ? $tab : 'links';
    }

    public static function page() {
        $tab  = self::tab();
        $base = admin_url('admin.php?page=relinkly');
        echo '<div class="wrap relinkly">';
        echo '<h1 class="wp-heading-inline"><span class="dashicons dashicons-admin-links" aria-hidden="true"></span> ' . esc_html__('Relinkly – Broken links', 'relinkly') . '</h1>';
        echo '<hr class="wp-header-end">';
        self::notices();
        echo '<nav class="nav-tab-wrapper">';
        foreach (['links' => __('Links', 'relinkly'), 'settings' => __('Settings', 'relinkly'), 'history' => __('Fix history', 'relinkly')] as $k => $label) {
            printf(
                '<a href="%1$s" class="nav-tab%2$s">%3$s</a>',
                esc_url('links' === $k ? $base : add_query_arg('tab', $k, $base)),
                $tab === $k ? ' nav-tab-active' : '',
                esc_html($label)
            );
        }
        echo '</nav>';
        if ('settings' === $tab) {
            self::settings();
        } elseif ('history' === $tab) {
            self::history();
        } else {
            self::links();
        }
        echo '</div>';
    }

    private static function notices() {
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- display only.
        if (isset($_GET['relinkly_saved'])) {
            echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__('Settings saved. A new scan has started in the background.', 'relinkly') . '</p></div>';
        }
        if (isset($_GET['relinkly_done'])) {
            $done = absint($_GET['relinkly_done']);
            $fail = isset($_GET['relinkly_fail']) ? absint($_GET['relinkly_fail']) : 0;
            /* translators: 1: links processed, 2: links that could not be processed. */
            $msg = sprintf(__('Done: %1$d link(s). Not possible: %2$d.', 'relinkly'), $done, $fail);
            echo '<div class="notice notice-' . ($fail ? 'warning' : 'success') . ' is-dismissible"><p>' . esc_html($msg) . '</p></div>';
        }
        // phpcs:enable
        if (defined('DISABLE_WP_CRON') && DISABLE_WP_CRON) {
            echo '<div class="notice notice-info"><p>' . esc_html__('WP-Cron is disabled on this site (DISABLE_WP_CRON). Background checks run only if your server runs wp-cron.php on a schedule. You can always use "Check now".', 'relinkly') . '</p></div>';
        }
    }

    private static function links() {
        $c     = Relinkly_Links::counts();
        $state = Relinkly_Indexer::state();
        $last  = (int) get_option('relinkly_last_run', 0);
        $base  = admin_url('admin.php?page=relinkly');

        echo '<div class="relinkly-cards">';
        $cards = [
            'broken'       => [__('Broken', 'relinkly'), $c['broken']],
            'redirect'     => [__('Redirects', 'relinkly'), $c['redirect']],
            'unverifiable' => [__('Could not verify', 'relinkly'), $c['unverifiable']],
            'ok'           => [__('Working', 'relinkly'), $c['ok']],
        ];
        foreach ($cards as $k => $card) {
            printf(
                '<a class="relinkly-card relinkly-card-%1$s" href="%2$s"><span class="relinkly-card-n">%3$s</span><span class="relinkly-card-l">%4$s</span></a>',
                esc_attr($k),
                esc_url(add_query_arg('status', $k, $base)),
                esc_html(number_format_i18n((int) $card[1])),
                esc_html($card[0])
            );
        }
        echo '</div>';

        echo '<div class="relinkly-scanbar">';
        echo '<button type="button" class="button button-primary" id="relinkly-run">' . esc_html__('Check now', 'relinkly') . '</button> ';
        echo '<button type="button" class="button" id="relinkly-full">' . esc_html__('Full rescan', 'relinkly') . '</button> ';
        printf(
            '<a class="button" href="%1$s">%2$s</a> ',
            esc_url(wp_nonce_url(admin_url('admin-post.php?action=relinkly_export'), 'relinkly_export')),
            esc_html__('Export CSV', 'relinkly')
        );
        echo '<span id="relinkly-progress" class="relinkly-progress" role="status" aria-live="polite">';
        $bits = [];
        if (!empty($state['running'])) {
            $bits[] = __('Reading content in the background…', 'relinkly');
        }
        $due = Relinkly_Links::count_due();
        if ($due > 0) {
            /* translators: %d: number of links waiting. */
            $bits[] = sprintf(_n('%d link waiting to be checked.', '%d links waiting to be checked.', $due, 'relinkly'), $due);
        }
        if ($last) {
            /* translators: %s: time difference. */
            $bits[] = sprintf(__('Last check: %s ago.', 'relinkly'), human_time_diff($last, time()));
        } else {
            $bits[] = __('Not checked yet.', 'relinkly');
        }
        echo esc_html(implode(' ', $bits));
        echo '</span></div>';

        $table = new Relinkly_List_Table();
        $table->prepare_items();
        $table->views();
        echo '<form method="get">';
        echo '<input type="hidden" name="page" value="relinkly" />';
        echo '<input type="hidden" name="status" value="' . esc_attr(Relinkly_List_Table::current_view()) . '" />';
        $table->search_box(__('Search URLs', 'relinkly'), 'relinkly-search');
        $table->display();
        echo '</form>';

        echo '<p class="description">' . esc_html__('Links are checked from your own server. A link is marked broken only after it fails twice, at least 30 minutes apart. "Could not verify" means the other site blocks automated checks (for example with a login or bot protection), so open it yourself before you change anything.', 'relinkly') . '</p>';
    }

    private static function settings() {
        $s     = Relinkly_Settings::all();
        $types = get_post_types(['public' => true], 'objects');
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="relinkly-settings">';
        echo '<input type="hidden" name="action" value="relinkly_save_settings" />';
        wp_nonce_field('relinkly_settings');
        echo '<table class="form-table" role="presentation"><tbody>';

        echo '<tr><th scope="row">' . esc_html__('Content to scan', 'relinkly') . '</th><td><fieldset>';
        foreach ($types as $type) {
            if ('attachment' === $type->name) {
                continue;
            }
            printf(
                '<label><input type="checkbox" name="relinkly[post_types][]" value="%1$s"%2$s /> %3$s</label><br />',
                esc_attr($type->name),
                checked(in_array($type->name, (array) $s['post_types'], true), true, false),
                esc_html($type->labels->name)
            );
        }
        self::checkbox('check_menus', $s, __('Custom links in navigation menus', 'relinkly'));
        echo '<p class="description">' . esc_html__('Only published content is scanned.', 'relinkly') . '</p>';
        echo '</fieldset></td></tr>';

        echo '<tr><th scope="row">' . esc_html__('What to check', 'relinkly') . '</th><td><fieldset>';
        self::checkbox('check_internal', $s, __('Internal links (to this site)', 'relinkly'));
        self::checkbox('check_external', $s, __('External links (to other sites)', 'relinkly'));
        self::checkbox('check_images', $s, __('Images (broken image sources)', 'relinkly'));
        echo '</fieldset></td></tr>';

        echo '<tr><th scope="row"><label for="relinkly-exclude">' . esc_html__('Exclude URLs', 'relinkly') . '</label></th><td>';
        echo '<textarea id="relinkly-exclude" name="relinkly[exclude]" rows="4" class="large-text code">' . esc_textarea($s['exclude']) . '</textarea>';
        echo '<p class="description">' . esc_html__('One per line. A URL is skipped if it contains the text; * is a wildcard. Example: example.com/affiliate/*', 'relinkly') . '</p></td></tr>';

        echo '<tr><th scope="row"><label for="relinkly-recheck">' . esc_html__('Recheck working links every', 'relinkly') . '</label></th><td>';
        printf('<input type="number" min="1" max="60" id="relinkly-recheck" name="relinkly[recheck_days]" value="%d" class="small-text" /> %s', (int) $s['recheck_days'], esc_html__('days', 'relinkly'));
        echo '</td></tr>';

        echo '<tr><th scope="row">' . esc_html__('Server load', 'relinkly') . '</th><td>';
        printf(
            '<label>%1$s <input type="number" min="5" max="50" name="relinkly[batch]" value="%2$d" class="small-text" /></label><br /><label>%3$s <input type="number" min="3" max="30" name="relinkly[timeout]" value="%4$d" class="small-text" /> %5$s</label>',
            esc_html__('Links checked per run (about one run per minute while work is waiting):', 'relinkly'),
            (int) $s['batch'],
            esc_html__('Timeout per request:', 'relinkly'),
            (int) $s['timeout'],
            esc_html__('seconds', 'relinkly')
        );
        echo '<p class="description">' . esc_html__('Each run stops after about 20 seconds, and contacts the same external site at most 3 times per run.', 'relinkly') . '</p></td></tr>';

        echo '<tr><th scope="row">' . esc_html__('Broken links on your site', 'relinkly') . '</th><td><fieldset>';
        self::checkbox('front_nofollow', $s, __('Add rel="nofollow" to confirmed broken links for visitors and search engines', 'relinkly'));
        self::checkbox('front_strike', $s, __('Show confirmed broken links with a line through them', 'relinkly'));
        echo '<p class="description">' . esc_html__('Off by default. Only changes the page sent to visitors, never your saved content.', 'relinkly') . '</p>';
        echo '</fieldset></td></tr>';

        echo '<tr><th scope="row">' . esc_html__('Weekly e-mail', 'relinkly') . '</th><td><fieldset>';
        self::checkbox('digest', $s, __('Send a weekly summary when broken links are found', 'relinkly'));
        printf(
            '<label for="relinkly-email">%1$s</label> <input type="email" id="relinkly-email" name="relinkly[digest_email]" value="%2$s" class="regular-text" />',
            esc_html__('Send to:', 'relinkly'),
            esc_attr($s['digest_email'])
        );
        echo '</fieldset></td></tr>';

        echo '</tbody></table>';
        submit_button(__('Save settings', 'relinkly'));
        echo '</form>';
    }

    private static function checkbox($key, $s, $label) {
        printf(
            '<label><input type="checkbox" name="relinkly[%1$s]" value="1"%2$s /> %3$s</label><br />',
            esc_attr($key),
            checked(!empty($s[$key]), true, false),
            esc_html($label)
        );
    }

    public static function save_settings() {
        if (!current_user_can(Relinkly_Plugin::cap())) {
            wp_die(esc_html__('You are not allowed to do this.', 'relinkly'));
        }
        check_admin_referer('relinkly_settings');
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized field by field in Relinkly_Settings::sanitize().
        $input = isset($_POST['relinkly']) && is_array($_POST['relinkly']) ? wp_unslash($_POST['relinkly']) : [];
        Relinkly_Settings::save(Relinkly_Settings::sanitize($input));
        Relinkly_Indexer::start_full();
        Relinkly_Links::refresh_broken_hashes();
        wp_safe_redirect(admin_url('admin.php?page=relinkly&tab=settings&relinkly_saved=1'));
        exit;
    }

    private static function history() {
        $log = get_option('relinkly_log', []);
        if (!is_array($log) || !$log) {
            echo '<p>' . esc_html__('No fixes yet. Every change you make from Relinkly is listed here.', 'relinkly') . '</p>';
            return;
        }
        echo '<p class="description">' . esc_html__('Posts are saved with a revision, so you can restore the previous version from the post editor (Revisions).', 'relinkly') . '</p>';
        echo '<table class="widefat striped"><thead><tr><th>' . esc_html__('When', 'relinkly') . '</th><th>' . esc_html__('Action', 'relinkly') . '</th><th>' . esc_html__('Where', 'relinkly') . '</th><th>' . esc_html__('Old URL', 'relinkly') . '</th><th>' . esc_html__('New URL', 'relinkly') . '</th><th>' . esc_html__('By', 'relinkly') . '</th></tr></thead><tbody>';
        foreach ($log as $e) {
            $user  = get_userdata((int) $e['user']);
            $where = 'menu' === $e['type'] ? __('Navigation menu', 'relinkly') : get_the_title((int) $e['id']);
            $link  = 'menu' === $e['type'] ? admin_url('nav-menus.php') : self::revisions_link((int) $e['id']);
            echo '<tr>';
            echo '<td>' . esc_html(wp_date(get_option('date_format') . ' ' . get_option('time_format'), (int) $e['time'])) . '</td>';
            echo '<td>' . esc_html('unlink' === $e['op'] ? __('Link removed', 'relinkly') : __('URL changed', 'relinkly')) . '</td>';
            echo '<td>' . ($link ? '<a href="' . esc_url($link) . '">' . esc_html($where) . '</a>' : esc_html($where)) . '</td>';
            echo '<td><code>' . esc_html($e['old']) . '</code></td>';
            echo '<td>' . ('' !== $e['new'] ? '<code>' . esc_html($e['new']) . '</code>' : '&mdash;') . '</td>';
            echo '<td>' . esc_html($user ? $user->display_name : '—') . '</td>';
            echo '</tr>';
        }
        echo '</tbody></table>';
    }

    private static function revisions_link($post_id) {
        $revs = wp_get_post_revisions($post_id, ['posts_per_page' => 1, 'fields' => 'ids']);
        if ($revs) {
            return admin_url('revision.php?revision=' . (int) reset($revs));
        }
        return get_edit_post_link($post_id, 'raw');
    }

    public static function export_csv() {
        if (!current_user_can(Relinkly_Plugin::cap())) {
            wp_die(esc_html__('You are not allowed to do this.', 'relinkly'));
        }
        check_admin_referer('relinkly_export');
        nocache_headers();
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename=relinkly-links-' . gmdate('Y-m-d') . '.csv');
        $out = fopen('php://output', 'w');
        fputcsv($out, ['url', 'status', 'http_code', 'final_url', 'error', 'last_checked_utc', 'internal', 'dismissed', 'used_in']);
        $page = 1;
        do {
            list($rows) = Relinkly_Links::query(['status' => '', 'per_page' => 500, 'page' => $page, 'orderby' => 'id', 'order' => 'asc']);
            foreach ($rows as $r) {
                $used = [];
                foreach (Relinkly_Links::instances((int) $r->id) as $i) {
                    $used[] = 'menu' === $i->source_type ? 'menu' : get_permalink((int) $i->source_id);
                }
                fputcsv($out, array_map([__CLASS__, 'csv_safe'], [$r->url, $r->status, $r->http_code, $r->final_url, $r->error, $r->last_checked, $r->is_internal, $r->dismissed, implode(' ', array_unique($used))]));
            }
            ++$page;
        } while (count($rows) === 500);
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- php://output stream.
        fclose($out);
        exit;
    }

    /**
     * Prevent spreadsheet formula injection.
     */
    public static function csv_safe($v) {
        $v = (string) $v;
        return ('' !== $v && in_array($v[0], ['=', '+', '-', '@'], true)) ? "'" . $v : $v;
    }
}
