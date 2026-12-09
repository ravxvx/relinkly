<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Dashboard widget, admin menu badge and the optional weekly e-mail.
 */
final class Relinkly_Notify {

    public static function init_admin() {
        add_action('wp_dashboard_setup', [__CLASS__, 'dashboard']);
    }

    public static function dashboard() {
        if (!current_user_can(Relinkly_Plugin::cap())) {
            return;
        }
        wp_add_dashboard_widget('relinkly_dashboard', __('Broken links (Relinkly)', 'relinkly'), [__CLASS__, 'widget']);
    }

    public static function widget() {
        $c     = Relinkly_Links::counts();
        $index = Relinkly_Indexer::state();
        $url   = admin_url('admin.php?page=relinkly');
        echo '<ul class="relinkly-widget">';
        printf(
            '<li><a href="%1$s"><strong>%2$d</strong> %3$s</a></li>',
            esc_url(add_query_arg('status', 'broken', $url)),
            (int) $c['broken'],
            esc_html__('broken', 'relinkly')
        );
        printf(
            '<li><a href="%1$s"><strong>%2$d</strong> %3$s</a></li>',
            esc_url(add_query_arg('status', 'redirect', $url)),
            (int) $c['redirect'],
            esc_html__('redirects', 'relinkly')
        );
        printf(
            '<li><a href="%1$s"><strong>%2$d</strong> %3$s</a></li>',
            esc_url(add_query_arg('status', 'unverifiable', $url)),
            (int) $c['unverifiable'],
            esc_html__('could not verify', 'relinkly')
        );
        printf('<li><strong>%1$d</strong> %2$s</li>', (int) $c['total'], esc_html__('links tracked', 'relinkly'));
        echo '</ul>';
        if (!empty($index['running']) || $c['unchecked'] > 0) {
            echo '<p>' . esc_html__('A scan is in progress in the background.', 'relinkly') . '</p>';
        }
    }

    /**
     * Weekly e-mail, only when enabled and only when something is broken.
     */
    public static function send_digest() {
        if (!Relinkly_Settings::get('digest')) {
            return;
        }
        $c = Relinkly_Links::counts();
        if ($c['broken'] < 1) {
            return;
        }
        list($rows) = Relinkly_Links::query(['status' => 'broken', 'per_page' => 20, 'orderby' => 'last_checked', 'order' => 'desc']);
        $site = wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES);
        /* translators: 1: number of broken links, 2: site name. */
        $subject = sprintf(_n('%1$d broken link on %2$s', '%1$d broken links on %2$s', $c['broken'], 'relinkly'), $c['broken'], $site);
        $lines   = [];
        foreach ($rows as $r) {
            $lines[] = '- ' . $r->url . ' (' . ($r->error ? $r->error : $r->http_code) . ')';
        }
        $body  = $subject . "\n\n" . implode("\n", $lines) . "\n\n";
        $body .= __('Fix them here:', 'relinkly') . ' ' . admin_url('admin.php?page=relinkly&status=broken') . "\n";
        $body .= __('You get this e-mail because the weekly summary is on in Relinkly settings.', 'relinkly') . "\n";
        wp_mail((string) Relinkly_Settings::get('digest_email'), $subject, $body);
        update_option('relinkly_last_digest', time(), false);
    }
}
