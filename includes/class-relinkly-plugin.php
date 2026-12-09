<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Bootstraps the plugin: hooks, background runner and capabilities.
 */
final class Relinkly_Plugin {

    const CRON_HOOK   = 'relinkly_cron';
    const NEXT_HOOK   = 'relinkly_continue';
    const DIGEST_HOOK = 'relinkly_digest';

    private static $instance = null;

    public static function instance() {
        if (null === self::$instance) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        Relinkly_Install::maybe_upgrade();

        add_action('init', [__CLASS__, 'schedule']);
        add_action(self::CRON_HOOK, [__CLASS__, 'run_background']);
        add_action(self::NEXT_HOOK, [__CLASS__, 'run_background']);
        add_action(self::DIGEST_HOOK, ['Relinkly_Notify', 'send_digest']);

        Relinkly_Indexer::init();
        Relinkly_Front::init();

        if (is_admin()) {
            Relinkly_Admin::init();
            Relinkly_Ajax::init();
            Relinkly_Notify::init_admin();
        }

        if (defined('WP_CLI') && WP_CLI) {
            WP_CLI::add_command('relinkly', 'Relinkly_CLI');
        }
    }

    /**
     * Capability needed to see and fix links.
     *
     * @return string
     */
    public static function cap() {
        return (string) apply_filters('relinkly_capability', 'manage_options');
    }

    public static function schedule() {
        if (!wp_next_scheduled(self::CRON_HOOK)) {
            wp_schedule_event(time() + MINUTE_IN_SECONDS, 'hourly', self::CRON_HOOK);
        }
        if (!wp_next_scheduled(self::DIGEST_HOOK)) {
            wp_schedule_event(time() + HOUR_IN_SECONDS, 'weekly', self::DIGEST_HOOK);
        }
    }

    /**
     * WP-Cron job: index a few posts, then check the links that are due, within a small time budget.
     * While there is work left it schedules itself again in a minute; when idle only the hourly event remains.
     */
    public static function run_background() {
        $progress = self::run(20);
        if (!$progress['done']) {
            self::continue_soon();
        }
    }

    /**
     * Ask WP-Cron for another run shortly (once).
     */
    public static function continue_soon() {
        if (!wp_next_scheduled(self::NEXT_HOOK)) {
            wp_schedule_single_event(time() + MINUTE_IN_SECONDS, self::NEXT_HOOK);
        }
    }

    /**
     * One unit of work, shared by WP-Cron, the "Check now" button and WP-CLI.
     *
     * @param int $seconds Time budget.
     * @return array Progress.
     */
    public static function run($seconds) {
        if (get_transient('relinkly_lock')) {
            return self::progress();
        }
        set_transient('relinkly_lock', 1, $seconds + 30);

        $deadline = microtime(true) + max(3, (int) $seconds);
        $indexed  = Relinkly_Indexer::process($deadline);
        $checked  = 0;
        if (microtime(true) < $deadline) {
            $checked = Relinkly_Checker::process_due($deadline);
        }
        update_option('relinkly_last_run', time(), false);

        delete_transient('relinkly_lock');

        $progress            = self::progress();
        $progress['indexed'] = $indexed;
        $progress['checked'] = $checked;
        return $progress;
    }

    /**
     * @return array
     */
    public static function progress() {
        $index = Relinkly_Indexer::state();
        $due   = Relinkly_Links::count_due();
        return [
            'indexing' => !empty($index['running']),
            'due'      => $due,
            'done'     => empty($index['running']) && 0 === $due,
            'counts'   => Relinkly_Links::counts(),
        ];
    }
}
