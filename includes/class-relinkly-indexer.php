<?php
if (!defined('ABSPATH')) {
    exit;
}

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- ID-cursor batches over wp_posts; WP_Query cannot page by "ID greater than".

/**
 * Keeps the link index in sync with content: full scans in batches, plus instant updates on save.
 */
final class Relinkly_Indexer {

    const STATE = 'relinkly_index';

    public static function init() {
        add_action('save_post', [__CLASS__, 'on_save'], 20, 2);
        add_action('deleted_post', [__CLASS__, 'on_delete']);
        add_action('wp_update_nav_menu_item', [__CLASS__, 'on_menu_item'], 20, 2);
    }

    public static function state() {
        $s = get_option(self::STATE, []);
        return is_array($s) ? $s : [];
    }

    private static function save_state(array $s) {
        update_option(self::STATE, $s, false);
    }

    /**
     * Begin a full scan: every tracked post type, then menus.
     */
    public static function start_full() {
        $types   = (array) Relinkly_Settings::get('post_types');
        $types[] = '__menus';
        self::save_state([
            'running' => 1,
            'queue'   => array_values($types),
            'cursor'  => 0,
            'started' => time(),
            'posts'   => 0,
        ]);
        Relinkly_Plugin::continue_soon();
    }

    /**
     * Index the next batch of content until the deadline.
     *
     * @param float $deadline microtime(true) limit.
     * @return int Number of items indexed.
     */
    public static function process($deadline) {
        global $wpdb;
        $s = self::state();
        if (empty($s['running'])) {
            return 0;
        }
        $done = 0;
        while (!empty($s['queue']) && microtime(true) < $deadline) {
            $type = $s['queue'][0];
            if ('__menus' === $type) {
                if (Relinkly_Settings::get('check_menus')) {
                    $done += self::index_all_menus();
                }
                array_shift($s['queue']);
                $s['cursor'] = 0;
                continue;
            }
            $ids = $wpdb->get_col($wpdb->prepare(
                'SELECT ID FROM %i WHERE post_type = %s AND post_status = %s AND ID > %d ORDER BY ID ASC LIMIT %d',
                $wpdb->posts,
                $type,
                'publish',
                (int) $s['cursor'],
                25
            ));
            if (!$ids) {
                array_shift($s['queue']);
                $s['cursor'] = 0;
                continue;
            }
            foreach ($ids as $id) {
                self::index_post((int) $id);
                $s['cursor'] = (int) $id;
                ++$done;
                ++$s['posts'];
                if (microtime(true) >= $deadline) {
                    break;
                }
            }
        }
        if (empty($s['queue'])) {
            $s['running']  = 0;
            $s['finished'] = time();
            self::prune_sources();
            Relinkly_Links::cleanup_orphans();
        }
        self::save_state($s);
        return $done;
    }

    /**
     * Forget content that is no longer published, deleted, or of a post type that is not tracked any more.
     */
    private static function prune_sources() {
        global $wpdb;
        $inst = Relinkly_Install::table('instances');
        $wpdb->query($wpdb->prepare(
            'DELETE i FROM %i i LEFT JOIN %i p ON p.ID = i.source_id WHERE i.source_type = %s AND (p.ID IS NULL OR p.post_status <> %s)',
            $inst,
            $wpdb->posts,
            'post',
            'publish'
        ));
        $types   = (array) Relinkly_Settings::get('post_types');
        $present = $wpdb->get_col($wpdb->prepare(
            'SELECT DISTINCT p.post_type FROM %i i INNER JOIN %i p ON p.ID = i.source_id WHERE i.source_type = %s',
            $inst,
            $wpdb->posts,
            'post'
        ));
        foreach ((array) $present as $type) {
            if (!in_array($type, $types, true)) {
                $wpdb->query($wpdb->prepare(
                    'DELETE i FROM %i i INNER JOIN %i p ON p.ID = i.source_id WHERE i.source_type = %s AND p.post_type = %s',
                    $inst,
                    $wpdb->posts,
                    'post',
                    $type
                ));
            }
        }
        if (!Relinkly_Settings::get('check_menus')) {
            $wpdb->delete($inst, ['source_type' => 'menu']);
        } else {
            $wpdb->query($wpdb->prepare(
                'DELETE i FROM %i i LEFT JOIN %i p ON p.ID = i.source_id WHERE i.source_type = %s AND p.ID IS NULL',
                $inst,
                $wpdb->posts,
                'menu'
            ));
        }
    }

    /**
     * (Re)index one post.
     *
     * @param int $post_id Post ID.
     */
    public static function index_post($post_id) {
        $post = get_post($post_id);
        if (!$post || 'publish' !== $post->post_status || !in_array($post->post_type, (array) Relinkly_Settings::get('post_types'), true)) {
            Relinkly_Links::cleanup_ids(Relinkly_Links::delete_source('post', $post_id));
            return;
        }
        $base  = get_permalink($post);
        $items = [];
        foreach (Relinkly_Extractor::extract($post->post_content, (bool) Relinkly_Settings::get('check_images')) as $found) {
            $link_id = self::link_id_for($found['raw'], $base ? $base : '');
            if ($link_id) {
                $items[] = [
                    'link_id' => $link_id,
                    'element' => $found['element'],
                    'anchor'  => $found['anchor'],
                    'raw_url' => $found['raw'],
                ];
            }
        }
        Relinkly_Links::replace_instances('post', $post_id, $items);
        if ($items && did_action('init')) {
            Relinkly_Plugin::continue_soon();
        }
    }

    /**
     * @param string $raw  URL as written.
     * @param string $base Page URL.
     * @return int 0 if the URL is not tracked.
     */
    private static function link_id_for($raw, $base) {
        $url = Relinkly_Url::normalize($raw, $base);
        if ('' === $url || Relinkly_Settings::is_excluded($url)) {
            return 0;
        }
        $internal = Relinkly_Url::is_internal($url);
        if (($internal && !Relinkly_Settings::get('check_internal')) || (!$internal && !Relinkly_Settings::get('check_external'))) {
            return 0;
        }
        return Relinkly_Links::upsert($url);
    }

    /**
     * Custom links in navigation menus (page/post menu items always point to existing content).
     *
     * @return int
     */
    private static function index_all_menus() {
        $items = get_posts([
            'post_type'      => 'nav_menu_item',
            'post_status'    => 'publish',
            // phpcs:ignore WordPress.WP.PostsPerPage.posts_per_page_posts_per_page -- menus rarely hold more than a few dozen custom links; bounded for safety.
            'posts_per_page' => 500,
            'fields'         => 'ids',
            'no_found_rows'  => true,
            // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- small, bounded query during a background scan.
            'meta_query'     => [['key' => '_menu_item_type', 'value' => 'custom']],
        ]);
        foreach ($items as $id) {
            self::index_menu_item((int) $id);
        }
        return count($items);
    }

    public static function index_menu_item($item_id) {
        if (!Relinkly_Settings::get('check_menus') || 'custom' !== get_post_meta($item_id, '_menu_item_type', true)) {
            Relinkly_Links::cleanup_ids(Relinkly_Links::delete_source('menu', $item_id));
            return;
        }
        $raw     = (string) get_post_meta($item_id, '_menu_item_url', true);
        $link_id = self::link_id_for($raw, home_url('/'));
        $items   = [];
        if ($link_id) {
            $items[] = [
                'link_id' => $link_id,
                'element' => 'menu',
                'anchor'  => substr((string) get_the_title($item_id), 0, 250),
                'raw_url' => $raw,
            ];
        }
        Relinkly_Links::replace_instances('menu', $item_id, $items);
    }

    /* Hooks */

    public static function on_save($post_id, $post) {
        if (wp_is_post_revision($post_id) || wp_is_post_autosave($post_id) || !$post) {
            return;
        }
        if ('nav_menu_item' === $post->post_type) {
            return;
        }
        self::index_post((int) $post_id);
    }

    public static function on_delete($post_id) {
        Relinkly_Links::cleanup_ids(array_merge(
            Relinkly_Links::delete_source('post', (int) $post_id),
            Relinkly_Links::delete_source('menu', (int) $post_id)
        ));
    }

    public static function on_menu_item($menu_id, $item_id) {
        self::index_menu_item((int) $item_id);
    }
}
