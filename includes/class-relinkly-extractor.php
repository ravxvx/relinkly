<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Finds links and images in saved HTML content.
 */
final class Relinkly_Extractor {

    /**
     * @param string $html         Post content.
     * @param bool   $with_images  Also return <img src>.
     * @return array[] Each: element (a|img), raw (attribute value), anchor (text).
     */
    public static function extract($html, $with_images = true) {
        $found = [];
        $html  = (string) $html;
        if ('' === $html || (false === stripos($html, '<a') && false === stripos($html, '<img'))) {
            return $found;
        }

        if (preg_match_all('#<a\b[^>]*>(.*?)</a\s*>#is', $html, $m, PREG_SET_ORDER)) {
            foreach ($m as $match) {
                $raw = self::attr($match[0], 'A', 'href');
                if (null === $raw || '' === trim($raw)) {
                    continue;
                }
                $text = trim(preg_replace('/\s+/', ' ', wp_strip_all_tags($match[1])));
                if ('' === $text) {
                    $alt  = self::attr($match[1], 'IMG', 'alt');
                    $text = $alt ? '[img] ' . $alt : (false !== stripos($match[1], '<img') ? '[img]' : '');
                }
                $found[] = [
                    'element' => 'a',
                    'raw'     => $raw,
                    'anchor'  => self::cut($text),
                ];
            }
        }

        if ($with_images) {
            $p = new WP_HTML_Tag_Processor($html);
            while ($p->next_tag('img')) {
                $src = $p->get_attribute('src');
                if (!is_string($src) || '' === trim($src)) {
                    continue;
                }
                $alt     = $p->get_attribute('alt');
                $found[] = [
                    'element' => 'img',
                    'raw'     => $src,
                    'anchor'  => self::cut(is_string($alt) ? $alt : ''),
                ];
            }
        }
        return $found;
    }

    /**
     * Read one attribute of the first matching tag in a fragment.
     *
     * @param string $fragment HTML.
     * @param string $tag      Tag name.
     * @param string $name     Attribute.
     * @return string|null
     */
    public static function attr($fragment, $tag, $name) {
        $p = new WP_HTML_Tag_Processor($fragment);
        if (!$p->next_tag($tag)) {
            return null;
        }
        $v = $p->get_attribute($name);
        return is_string($v) ? $v : null;
    }

    private static function cut($text) {
        $text = (string) $text;
        if (function_exists('mb_substr')) {
            return mb_substr($text, 0, 250);
        }
        return substr($text, 0, 250);
    }
}
