<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Optional: mark confirmed broken links for visitors (off by default, nothing runs when off).
 */
final class Relinkly_Front {

    public static function init() {
        if (is_admin()) {
            return;
        }
        if (!Relinkly_Settings::get('front_nofollow') && !Relinkly_Settings::get('front_strike')) {
            return;
        }
        add_filter('the_content', [__CLASS__, 'filter'], 99);
        if (Relinkly_Settings::get('front_strike')) {
            add_action('wp_enqueue_scripts', [__CLASS__, 'style']);
        }
    }

    public static function style() {
        wp_register_style('relinkly-front', false, [], RELINKLY_VERSION);
        wp_enqueue_style('relinkly-front');
        wp_add_inline_style('relinkly-front', 'a.relinkly-broken{text-decoration:line-through;}');
    }

    public static function filter($content) {
        if (false === stripos((string) $content, '<a')) {
            return $content;
        }
        $broken = Relinkly_Links::broken_hashes();
        if (!$broken) {
            return $content;
        }
        $base = get_permalink();
        $p    = new WP_HTML_Tag_Processor($content);
        while ($p->next_tag('a')) {
            $href = $p->get_attribute('href');
            if (!is_string($href)) {
                continue;
            }
            $url = Relinkly_Url::normalize($href, $base ? $base : '');
            if ('' === $url || !isset($broken[Relinkly_Url::hash($url)])) {
                continue;
            }
            $p->add_class('relinkly-broken');
            if (Relinkly_Settings::get('front_nofollow')) {
                $rel   = (string) $p->get_attribute('rel');
                $parts = array_filter(preg_split('/\s+/', $rel));
                if (!in_array('nofollow', $parts, true)) {
                    $parts[] = 'nofollow';
                }
                $p->set_attribute('rel', implode(' ', $parts));
            }
        }
        return $p->get_updated_html();
    }
}
