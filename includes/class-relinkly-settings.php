<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Plugin settings.
 */
final class Relinkly_Settings {

    const OPTION = 'relinkly_settings';

    private static $cache = null;

    public static function defaults() {
        $types = array_values(array_diff(get_post_types(['public' => true]), ['attachment']));
        return [
            'post_types'     => $types ? $types : ['post', 'page'],
            'check_images'   => 1,
            'check_menus'    => 1,
            'check_internal' => 1,
            'check_external' => 1,
            'recheck_days'   => 7,
            'timeout'        => 10,
            'batch'          => 15,
            'exclude'        => '',
            'front_nofollow' => 0,
            'front_strike'   => 0,
            'digest'         => 0,
            'digest_email'   => (string) get_option('admin_email'),
        ];
    }

    public static function all() {
        if (null === self::$cache) {
            $saved       = get_option(self::OPTION, []);
            self::$cache = array_merge(self::defaults(), is_array($saved) ? $saved : []);
        }
        return self::$cache;
    }

    public static function get($key) {
        $all = self::all();
        return $all[$key] ?? null;
    }

    public static function flush() {
        self::$cache = null;
    }

    /**
     * @param array $input Raw input (already unslashed).
     * @return array
     */
    public static function sanitize(array $input) {
        $public = get_post_types(['public' => true]);
        $types  = [];
        foreach ((array) ($input['post_types'] ?? []) as $t) {
            $t = sanitize_key($t);
            if (isset($public[$t]) && 'attachment' !== $t) {
                $types[] = $t;
            }
        }
        $email = sanitize_email((string) ($input['digest_email'] ?? ''));

        $exclude = [];
        foreach (preg_split('/\r\n|\r|\n/', (string) ($input['exclude'] ?? '')) as $line) {
            $line = trim(sanitize_text_field($line));
            if ('' !== $line) {
                $exclude[] = $line;
            }
        }

        return [
            'post_types'     => $types,
            'check_images'   => empty($input['check_images']) ? 0 : 1,
            'check_menus'    => empty($input['check_menus']) ? 0 : 1,
            'check_internal' => empty($input['check_internal']) ? 0 : 1,
            'check_external' => empty($input['check_external']) ? 0 : 1,
            'recheck_days'   => min(60, max(1, absint($input['recheck_days'] ?? 7))),
            'timeout'        => min(30, max(3, absint($input['timeout'] ?? 10))),
            'batch'          => min(50, max(5, absint($input['batch'] ?? 15))),
            'exclude'        => implode("\n", array_slice($exclude, 0, 200)),
            'front_nofollow' => empty($input['front_nofollow']) ? 0 : 1,
            'front_strike'   => empty($input['front_strike']) ? 0 : 1,
            'digest'         => empty($input['digest']) ? 0 : 1,
            'digest_email'   => is_email($email) ? $email : (string) get_option('admin_email'),
        ];
    }

    public static function save(array $values) {
        update_option(self::OPTION, $values, false);
        self::flush();
    }

    /**
     * Exclusion patterns: one per line, matched as a plain substring of the URL. "*" is a wildcard.
     *
     * @param string $url URL.
     * @return bool
     */
    public static function is_excluded($url) {
        $lines = array_filter(array_map('trim', explode("\n", (string) self::get('exclude'))));
        foreach ($lines as $pattern) {
            if (false !== strpos($pattern, '*')) {
                $regex = '#' . str_replace('\*', '.*', preg_quote($pattern, '#')) . '#i';
                if (preg_match($regex, $url)) {
                    return true;
                }
            } elseif (false !== stripos($url, $pattern)) {
                return true;
            }
        }
        return false;
    }
}
