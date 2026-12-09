<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Applies fixes to the content that contains a link: change the URL or remove the link (keep its text).
 * Posts are saved with wp_update_post(), so WordPress keeps a revision you can restore.
 */
final class Relinkly_Fixer {

    /**
     * Replace a link everywhere it is used.
     *
     * @param object $link    Link row.
     * @param string $new_url New URL.
     * @return array changed (int), skipped (int).
     */
    public static function replace($link, $new_url) {
        return self::apply($link, 'replace', $new_url);
    }

    /**
     * Remove the <a> tag but keep the text, everywhere the link is used. Menu items are left alone.
     *
     * @param object $link Link row.
     * @return array
     */
    public static function unlink($link) {
        return self::apply($link, 'unlink', '');
    }

    private static function apply($link, $op, $new_url) {
        $changed = 0;
        $skipped = 0;
        $by_src  = [];
        foreach (Relinkly_Links::instances((int) $link->id) as $inst) {
            $by_src[$inst->source_type . ':' . $inst->source_id][] = $inst;
        }

        foreach ($by_src as $key => $instances) {
            list($type, $id) = explode(':', $key);
            $id              = (int) $id;

            if ('menu' === $type) {
                if ('replace' !== $op || !current_user_can('edit_theme_options')) {
                    ++$skipped;
                    continue;
                }
                update_post_meta($id, '_menu_item_url', esc_url_raw($new_url));
                Relinkly_Indexer::index_menu_item($id);
                self::log($op, 'menu', $id, $link->url, $new_url);
                ++$changed;
                continue;
            }

            $post = get_post($id);
            if (!$post || !current_user_can('edit_post', $id)) {
                ++$skipped;
                continue;
            }
            $content = (string) $post->post_content;
            $raws    = array_unique(wp_list_pluck($instances, 'raw_url'));
            $new     = $content;
            foreach ($raws as $raw) {
                $new = 'replace' === $op ? self::replace_in_html($new, $raw, $new_url) : self::unlink_in_html($new, $raw);
            }
            if ($new === $content) {
                ++$skipped;
                continue;
            }
            $result = wp_update_post([
                'ID'           => $id,
                'post_content' => wp_slash($new),
            ], true);
            if (is_wp_error($result)) {
                ++$skipped;
                continue;
            }
            self::log($op, 'post', $id, $link->url, $new_url);
            ++$changed;
        }
        return ['changed' => $changed, 'skipped' => $skipped];
    }

    /**
     * Swap href/src values equal to $old, plus the same URL in block attributes.
     *
     * @param string $html HTML.
     * @param string $old  URL as written.
     * @param string $new  New URL.
     * @return string
     */
    public static function replace_in_html($html, $old, $new) {
        $p = new WP_HTML_Tag_Processor($html);
        while ($p->next_tag()) {
            $tag = $p->get_tag();
            foreach (['A' => 'href', 'IMG' => 'src'] as $t => $attr) {
                if ($t === $tag && $p->get_attribute($attr) === $old) {
                    $p->set_attribute($attr, $new);
                }
            }
        }
        $html = $p->get_updated_html();

        // Block editor comments can repeat the URL in their JSON attributes (e.g. "url":"…").
        $pairs = [];
        foreach ([0, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_QUOT] as $flags) {
            foreach ([JSON_UNESCAPED_SLASHES, 0] as $slashes) {
                $from = self::block_json_string($old, $flags | $slashes);
                if (!isset($pairs[$from])) {
                    $pairs[$from] = self::block_json_string($new, $flags | $slashes);
                }
            }
        }
        if (false !== strpos($html, '<!-- wp:')) {
            $html = preg_replace_callback(
                '#<!--\s+wp:[^>]*?-->#s',
                static function ($m) use ($pairs) {
                    return strtr($m[0], $pairs);
                },
                $html
            );
        }
        return $html;
    }

    /**
     * Encode a URL the way the block editor writes it inside a comment: a JSON string with &, <, >, " and -- escaped.
     */
    private static function block_json_string($url, $flags) {
        $s = (string) wp_json_encode((string) $url, $flags | JSON_UNESCAPED_UNICODE);
        if ($flags & JSON_HEX_TAG) {
            $s = str_replace(['\\u003C', '\\u003E', '--'], ['\\u003c', '\\u003e', '\\u002d\\u002d'], $s);
        }
        return $s;
    }

    /**
     * Replace <a href="$old">text</a> with text.
     *
     * @param string $html HTML.
     * @param string $old  URL as written.
     * @return string
     */
    public static function unlink_in_html($html, $old) {
        return preg_replace_callback(
            '#<a\b[^>]*>(.*?)</a\s*>#is',
            static function ($m) use ($old) {
                $href = Relinkly_Extractor::attr($m[0], 'A', 'href');
                return $href === $old ? $m[1] : $m[0];
            },
            $html
        );
    }

    /**
     * Keep a short history of fixes (last 100).
     */
    private static function log($op, $type, $id, $old, $new) {
        $log = get_option('relinkly_log', []);
        $log = is_array($log) ? $log : [];
        array_unshift($log, [
            'time' => time(),
            'user' => get_current_user_id(),
            'op'   => $op,
            'type' => $type,
            'id'   => (int) $id,
            'old'  => (string) $old,
            'new'  => (string) $new,
        ]);
        update_option('relinkly_log', array_slice($log, 0, 100), false);
    }

    /**
     * Suggest an existing page for a broken internal link, by its slug. Local lookup only.
     *
     * @param object $link Link row.
     * @return WP_Post|null
     */
    public static function suggest($link) {
        if (empty($link->is_internal)) {
            return null;
        }
        $path = trim((string) wp_parse_url((string) $link->url, PHP_URL_PATH), '/');
        if ('' === $path) {
            return null;
        }
        $parts = explode('/', $path);
        $slug  = sanitize_title(urldecode((string) end($parts)));
        if ('' === $slug) {
            return null;
        }
        $q = new WP_Query([
            'name'                   => $slug,
            'post_type'              => (array) Relinkly_Settings::get('post_types'),
            'post_status'            => 'publish',
            'posts_per_page'         => 1,
            'no_found_rows'          => true,
            'update_post_meta_cache' => false,
            'update_post_term_cache' => false,
        ]);
        if (!$q->posts) {
            return null;
        }
        $post = $q->posts[0];
        $url  = get_permalink($post);
        if (!$url || untrailingslashit($url) === untrailingslashit((string) $link->url)) {
            return null;
        }
        return $post;
    }
}
