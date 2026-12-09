<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * URL helpers: which URLs are checkable, absolute form, internal or external.
 */
final class Relinkly_Url {

    /**
     * Turn a URL as written in content into the absolute URL to check (without #fragment).
     * Returns '' for things that are not web links (mailto:, tel:, #anchor, javascript:…).
     *
     * @param string $raw  URL as written.
     * @param string $base Page URL used to resolve relative links.
     * @return string
     */
    public static function normalize($raw, $base = '') {
        $url = trim(html_entity_decode((string) $raw, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        if ('' === $url || '#' === $url[0] || strlen($url) > 2000) {
            return '';
        }
        // Shortcodes or template tags inside a URL cannot be checked reliably.
        if (false !== strpos($url, '[') || false !== strpos($url, '{{')) {
            return '';
        }
        if (preg_match('#^([a-z][a-z0-9+.\-]*):#i', $url, $m)) {
            $scheme = strtolower($m[1]);
            if (!in_array($scheme, ['http', 'https'], true)) {
                return '';
            }
        } elseif (0 === strpos($url, '//')) {
            $url = (is_ssl() ? 'https:' : 'http:') . $url;
        } else {
            $base = $base ? $base : home_url('/');
            $url  = WP_Http::make_absolute_url($url, $base);
        }

        $hash = strpos($url, '#');
        if (false !== $hash) {
            $url = substr($url, 0, $hash);
        }
        $url = str_replace(' ', '%20', $url);

        $parts = wp_parse_url($url);
        if (empty($parts['host'])) {
            return '';
        }
        return $url;
    }

    /**
     * @param string $url Absolute URL.
     * @return string
     */
    public static function host($url) {
        $host = wp_parse_url($url, PHP_URL_HOST);
        return $host ? strtolower((string) $host) : '';
    }

    /**
     * @param string $url Absolute URL.
     * @return bool
     */
    public static function is_internal($url) {
        $site = self::host(home_url('/'));
        $host = self::host($url);
        if ('' === $host) {
            return false;
        }
        $strip = static function ($h) {
            return 0 === strpos($h, 'www.') ? substr($h, 4) : $h;
        };
        return $strip($site) === $strip($host);
    }

    /**
     * @param string $url Absolute URL.
     * @return string
     */
    public static function hash($url) {
        return md5($url);
    }
}
