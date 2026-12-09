<?php
if (!defined('ABSPATH')) {
    exit;
}

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables; results change on every check, so they are not cached.

/**
 * Storage of links and where they are used.
 */
final class Relinkly_Links {

    const STATUSES = ['unchecked', 'ok', 'redirect', 'suspect', 'broken', 'unverifiable'];

    public static function labels() {
        return [
            'broken'       => __('Broken', 'relinkly'),
            'redirect'     => __('Redirects', 'relinkly'),
            'suspect'      => __('Rechecking', 'relinkly'),
            'unverifiable' => __('Could not verify', 'relinkly'),
            'ok'           => __('Working', 'relinkly'),
            'unchecked'    => __('Not checked yet', 'relinkly'),
        ];
    }

    private static function now() {
        return current_time('mysql', true);
    }

    /**
     * Find or create a link row.
     *
     * @param string $url Absolute URL.
     * @return int
     */
    public static function upsert($url) {
        global $wpdb;
        $t    = Relinkly_Install::table('links');
        $hash = Relinkly_Url::hash($url);
        $id   = $wpdb->get_var($wpdb->prepare('SELECT id FROM %i WHERE url_hash = %s', $t, $hash));
        if ($id) {
            return (int) $id;
        }
        $wpdb->insert($t, [
            'url'         => $url,
            'url_hash'    => $hash,
            'host'        => substr(Relinkly_Url::host($url), 0, 191),
            'is_internal' => Relinkly_Url::is_internal($url) ? 1 : 0,
            'status'      => 'unchecked',
            'next_check'  => self::now(),
            'created_at'  => self::now(),
        ]);
        return (int) $wpdb->insert_id;
    }

    /**
     * @param string $type  Source type (post|menu).
     * @param int    $id    Source ID.
     * @param array  $items Rows: link_id, element, anchor, raw_url.
     */
    public static function replace_instances($type, $id, array $items) {
        global $wpdb;
        $t   = Relinkly_Install::table('instances');
        $old = self::delete_source($type, $id);
        foreach ($items as $item) {
            $wpdb->insert($t, [
                'link_id'     => (int) $item['link_id'],
                'source_type' => $type,
                'source_id'   => (int) $id,
                'element'     => $item['element'],
                'anchor'      => $item['anchor'],
                'raw_url'     => $item['raw_url'],
            ]);
        }
        self::cleanup_ids($old);
    }

    /**
     * Remove the instances of one source.
     *
     * @return int[] Link IDs the source used.
     */
    public static function delete_source($type, $id) {
        global $wpdb;
        $t   = Relinkly_Install::table('instances');
        $ids = $wpdb->get_col($wpdb->prepare('SELECT DISTINCT link_id FROM %i WHERE source_type = %s AND source_id = %d', $t, $type, (int) $id));
        if ($ids) {
            $wpdb->delete($t, ['source_type' => $type, 'source_id' => (int) $id]);
        }
        return array_map('intval', (array) $ids);
    }

    /**
     * Delete the given links if nothing uses them any more.
     *
     * @param int[] $ids Link IDs.
     */
    public static function cleanup_ids(array $ids) {
        global $wpdb;
        foreach (array_unique($ids) as $id) {
            if (0 === self::count_instances($id)) {
                $wpdb->delete(Relinkly_Install::table('links'), ['id' => (int) $id]);
            }
        }
    }

    /**
     * Remove links that are no longer used anywhere.
     */
    public static function cleanup_orphans() {
        global $wpdb;
        $wpdb->query($wpdb->prepare(
            'DELETE l FROM %i l LEFT JOIN %i i ON i.link_id = l.id WHERE i.id IS NULL',
            Relinkly_Install::table('links'),
            Relinkly_Install::table('instances')
        ));
    }

    public static function get($id) {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE id = %d', Relinkly_Install::table('links'), (int) $id));
    }

    public static function update($id, array $data) {
        global $wpdb;
        $wpdb->update(Relinkly_Install::table('links'), $data, ['id' => (int) $id]);
    }

    /**
     * @param int $link_id Link.
     * @return array
     */
    public static function instances($link_id) {
        global $wpdb;
        return $wpdb->get_results($wpdb->prepare('SELECT * FROM %i WHERE link_id = %d ORDER BY id LIMIT 200', Relinkly_Install::table('instances'), (int) $link_id));
    }

    public static function count_instances($link_id) {
        global $wpdb;
        return (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i WHERE link_id = %d', Relinkly_Install::table('instances'), (int) $link_id));
    }

    /**
     * @return array status => count (not dismissed), plus 'dismissed' and 'total'.
     */
    public static function counts() {
        global $wpdb;
        $out = array_fill_keys(self::STATUSES, 0);
        $rows = $wpdb->get_results($wpdb->prepare('SELECT status, COUNT(*) n FROM %i WHERE dismissed = %d GROUP BY status', Relinkly_Install::table('links'), 0));
        foreach ((array) $rows as $r) {
            if (isset($out[$r->status])) {
                $out[$r->status] = (int) $r->n;
            }
        }
        $out['dismissed'] = (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i WHERE dismissed = %d', Relinkly_Install::table('links'), 1));
        $out['total']     = array_sum(array_intersect_key($out, array_flip(self::STATUSES)));
        return $out;
    }

    public static function count_due() {
        global $wpdb;
        return (int) $wpdb->get_var($wpdb->prepare(
            'SELECT COUNT(*) FROM %i WHERE dismissed = %d AND next_check <= %s',
            Relinkly_Install::table('links'),
            0,
            self::now()
        ));
    }

    public static function due($limit) {
        global $wpdb;
        return $wpdb->get_results($wpdb->prepare(
            'SELECT * FROM %i WHERE dismissed = %d AND next_check <= %s ORDER BY next_check ASC, id ASC LIMIT %d',
            Relinkly_Install::table('links'),
            0,
            self::now(),
            (int) $limit
        ));
    }

    /**
     * Make every link due now (full recheck).
     */
    public static function mark_all_due() {
        global $wpdb;
        $wpdb->query($wpdb->prepare('UPDATE %i SET next_check = %s WHERE dismissed = %d', Relinkly_Install::table('links'), self::now(), 0));
    }

    /**
     * List query for the admin table.
     *
     * @param array $args status ('' = all), dismissed (0|1), search, scope (all|internal|external), orderby, order, per_page, page.
     * @return array [rows, total]
     */
    public static function query(array $args) {
        global $wpdb;
        $t        = Relinkly_Install::table('links');
        $status   = in_array($args['status'] ?? '', self::STATUSES, true) ? $args['status'] : '';
        $dismiss  = empty($args['dismissed']) ? 0 : 1;
        $search   = (string) ($args['search'] ?? '');
        $like     = '' === $search ? '' : '%' . $wpdb->esc_like($search) . '%';
        $scope    = $args['scope'] ?? 'all';
        $internal = 'internal' === $scope ? 1 : ('external' === $scope ? 0 : -1);
        $orderby  = in_array($args['orderby'] ?? '', ['url', 'http_code', 'last_checked', 'status', 'id'], true) ? $args['orderby'] : 'id';
        $per_page = max(1, (int) ($args['per_page'] ?? 20));
        $offset   = max(0, ((int) ($args['page'] ?? 1) - 1) * $per_page);

        $total = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM %i WHERE dismissed = %d AND (%s = '' OR status = %s) AND (%s = '' OR url LIKE %s) AND (%d = -1 OR is_internal = %d)",
            $t,
            $dismiss,
            $status,
            $status,
            $like,
            $like,
            $internal,
            $internal
        ));

        if ('asc' === strtolower((string) ($args['order'] ?? 'desc'))) {
            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT * FROM %i WHERE dismissed = %d AND (%s = '' OR status = %s) AND (%s = '' OR url LIKE %s) AND (%d = -1 OR is_internal = %d) ORDER BY %i ASC, id ASC LIMIT %d OFFSET %d",
                $t,
                $dismiss,
                $status,
                $status,
                $like,
                $like,
                $internal,
                $internal,
                $orderby,
                $per_page,
                $offset
            ));
        } else {
            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT * FROM %i WHERE dismissed = %d AND (%s = '' OR status = %s) AND (%s = '' OR url LIKE %s) AND (%d = -1 OR is_internal = %d) ORDER BY %i DESC, id DESC LIMIT %d OFFSET %d",
                $t,
                $dismiss,
                $status,
                $status,
                $like,
                $like,
                $internal,
                $internal,
                $orderby,
                $per_page,
                $offset
            ));
        }
        return [(array) $rows, $total];
    }

    /**
     * URLs confirmed broken (for the optional front-end marking). Cached in an option.
     *
     * @return array hash => 1
     */
    public static function broken_hashes() {
        $cached = get_option('relinkly_broken_urls', null);
        if (is_array($cached)) {
            return $cached;
        }
        return self::refresh_broken_hashes();
    }

    public static function refresh_broken_hashes() {
        global $wpdb;
        $hashes = $wpdb->get_col($wpdb->prepare(
            'SELECT url_hash FROM %i WHERE status = %s AND dismissed = %d LIMIT 5000',
            Relinkly_Install::table('links'),
            'broken',
            0
        ));
        $map = array_fill_keys((array) $hashes, 1);
        update_option('relinkly_broken_urls', $map, false);
        return $map;
    }
}
