<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Find and check broken links from the command line.
 */
class Relinkly_CLI {

    /**
     * Scan content and check links until everything due is checked.
     *
     * ## OPTIONS
     *
     * [--full]
     * : Re-read all content and check every link again.
     *
     * ## EXAMPLES
     *
     *     wp relinkly scan
     *     wp relinkly scan --full
     *
     * @param array $args       Positional.
     * @param array $assoc_args Named.
     */
    public function scan($args, $assoc_args) {
        if (!empty($assoc_args['full'])) {
            Relinkly_Indexer::start_full();
            Relinkly_Links::mark_all_due();
        }
        delete_transient('relinkly_lock');
        $rounds = 0;
        do {
            $p = Relinkly_Plugin::run(30);
            WP_CLI::log(sprintf('Indexed %d, checked %d, waiting %d', $p['indexed'] ?? 0, $p['checked'] ?? 0, $p['due']));
            ++$rounds;
        } while (!$p['done'] && $rounds < 1000);
        $this->stats([], []);
    }

    /**
     * Show link counts by status.
     *
     * @param array $args       Positional.
     * @param array $assoc_args Named.
     */
    public function stats($args, $assoc_args) {
        $c    = Relinkly_Links::counts();
        $rows = [];
        foreach (Relinkly_Links::labels() as $k => $label) {
            $rows[] = ['status' => $k, 'label' => $label, 'links' => $c[$k]];
        }
        $rows[] = ['status' => 'dismissed', 'label' => 'Dismissed', 'links' => $c['dismissed']];
        WP_CLI\Utils\format_items('table', $rows, ['status', 'label', 'links']);
    }

    /**
     * List links.
     *
     * ## OPTIONS
     *
     * [--status=<status>]
     * : broken, redirect, suspect, unverifiable, ok, unchecked or all.
     * ---
     * default: broken
     * ---
     *
     * [--format=<format>]
     * : table, csv, json.
     * ---
     * default: table
     * ---
     *
     * @subcommand list
     * @param array $args       Positional.
     * @param array $assoc_args Named.
     */
    public function list_($args, $assoc_args) {
        $status = $assoc_args['status'] ?? 'broken';
        list($rows) = Relinkly_Links::query([
            'status'   => 'all' === $status ? '' : $status,
            'per_page' => 5000,
            'orderby'  => 'id',
            'order'    => 'asc',
        ]);
        $items = [];
        foreach ($rows as $r) {
            $items[] = [
                'id'        => $r->id,
                'url'       => $r->url,
                'status'    => $r->status,
                'code'      => $r->http_code,
                'final_url' => $r->final_url,
                'error'     => $r->error,
                'used_in'   => Relinkly_Links::count_instances((int) $r->id),
            ];
        }
        WP_CLI\Utils\format_items($assoc_args['format'] ?? 'table', $items, ['id', 'url', 'status', 'code', 'final_url', 'error', 'used_in']);
    }
}
