<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Database tables, activation and upgrades.
 */
final class Relinkly_Install {

    public static function table($name) {
        global $wpdb;
        return $wpdb->prefix . 'relinkly_' . $name;
    }

    public static function activate() {
        self::install_tables();
        add_option('relinkly_settings', Relinkly_Settings::defaults(), '', false);
        // Start the first full scan in the background.
        Relinkly_Indexer::start_full();
    }

    public static function deactivate() {
        wp_clear_scheduled_hook(Relinkly_Plugin::CRON_HOOK);
        wp_clear_scheduled_hook(Relinkly_Plugin::DIGEST_HOOK);
        wp_clear_scheduled_hook(Relinkly_Plugin::NEXT_HOOK);
        delete_transient('relinkly_lock');
    }

    public static function maybe_upgrade() {
        if (get_option('relinkly_db_version') !== RELINKLY_DB_VERSION) {
            self::install_tables();
        }
    }

    public static function install_tables() {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $c = $wpdb->get_charset_collate();

        $sql   = [];
        $sql[] = 'CREATE TABLE ' . self::table('links') . " (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            url text NOT NULL,
            url_hash char(32) NOT NULL,
            host varchar(191) NOT NULL DEFAULT '',
            is_internal tinyint(1) NOT NULL DEFAULT 0,
            status varchar(20) NOT NULL DEFAULT 'unchecked',
            http_code smallint(5) NOT NULL DEFAULT 0,
            final_url text NULL,
            error varchar(255) NOT NULL DEFAULT '',
            fail_count tinyint(3) unsigned NOT NULL DEFAULT 0,
            response_ms int(10) unsigned NOT NULL DEFAULT 0,
            first_failure datetime NULL,
            last_checked datetime NULL,
            next_check datetime NOT NULL,
            dismissed tinyint(1) NOT NULL DEFAULT 0,
            created_at datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY url_hash (url_hash),
            KEY status (status),
            KEY next_check (next_check)
        ) $c;";

        $sql[] = 'CREATE TABLE ' . self::table('instances') . " (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            link_id bigint(20) unsigned NOT NULL,
            source_type varchar(20) NOT NULL DEFAULT 'post',
            source_id bigint(20) unsigned NOT NULL,
            element varchar(10) NOT NULL DEFAULT 'a',
            anchor varchar(255) NOT NULL DEFAULT '',
            raw_url text NOT NULL,
            PRIMARY KEY  (id),
            KEY link_id (link_id),
            KEY source (source_type,source_id)
        ) $c;";

        foreach ($sql as $q) {
            dbDelta($q);
        }
        update_option('relinkly_db_version', RELINKLY_DB_VERSION, false);
    }
}
