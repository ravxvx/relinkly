<?php
/**
 * Plugin Name: Relinkly – Broken Link Checker & Fixer
 * Description: Lightweight broken link checker that runs on your own server: finds broken links, broken images and redirects in your content and menus, and lets you fix them in one click. No account, no cloud.
 * Version: 1.0.0
 * Author: SmartSite.ie
 * Author URI: https://smartsite.ie/
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: relinkly
 * Domain Path: /languages
 * Requires at least: 6.2
 * Requires PHP: 7.4
 */

if (!defined('ABSPATH')) {
    exit;
}

define('RELINKLY_VERSION', '1.0.0');
define('RELINKLY_DB_VERSION', '1.0.0');
define('RELINKLY_FILE', __FILE__);
define('RELINKLY_DIR', plugin_dir_path(__FILE__));
define('RELINKLY_URL', plugin_dir_url(__FILE__));

spl_autoload_register(static function ($class) {
    if (strpos($class, 'Relinkly_') !== 0) {
        return;
    }
    $file = RELINKLY_DIR . 'includes/class-' . strtolower(str_replace('_', '-', $class)) . '.php';
    if (is_readable($file)) {
        require_once $file;
    }
});

register_activation_hook(__FILE__, ['Relinkly_Install', 'activate']);
register_deactivation_hook(__FILE__, ['Relinkly_Install', 'deactivate']);

add_action('plugins_loaded', static function () {
    Relinkly_Plugin::instance();
});
