<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Checks links over HTTP from your own server and classifies the result.
 *
 * A link is only marked Broken after two failed checks at least 30 minutes apart,
 * so a short outage of the other site does not produce false alarms.
 */
final class Relinkly_Checker {

    const MAX_REDIRECTS = 5;
    const PER_HOST      = 3;
    const PER_HOST_SELF = 10;

    /**
     * Check due links until the deadline.
     *
     * @param float $deadline microtime(true) limit.
     * @return int Links checked.
     */
    public static function process_due($deadline) {
        $batch   = (int) Relinkly_Settings::get('batch');
        $rows    = Relinkly_Links::due($batch * 3);
        $per     = [];
        $checked = 0;
        $changed = false;
        foreach ($rows as $row) {
            if (microtime(true) >= $deadline || $checked >= $batch) {
                break;
            }
            // Be polite: only a few requests to the same external site per run.
            $host       = (string) $row->host;
            $per[$host] = ($per[$host] ?? 0) + 1;
            if ($per[$host] > ($row->is_internal ? self::PER_HOST_SELF : self::PER_HOST)) {
                continue;
            }
            $before = $row->status;
            $after  = self::check_and_store($row);
            if (('broken' === $before) !== ('broken' === $after)) {
                $changed = true;
            }
            ++$checked;
        }
        if ($changed) {
            Relinkly_Links::refresh_broken_hashes();
        }
        return $checked;
    }

    /**
     * Check one link row and save the result.
     *
     * @param object $row Link row.
     * @return string New status.
     */
    public static function check_and_store($row) {
        $r       = self::check((string) $row->url);
        $now     = time();
        $recheck = (int) Relinkly_Settings::get('recheck_days') * DAY_IN_SECONDS;
        $data    = [
            'http_code'    => (int) $r['code'],
            'final_url'    => $r['final_url'],
            'error'        => substr((string) $r['error'], 0, 250),
            'response_ms'  => (int) $r['ms'],
            'last_checked' => gmdate('Y-m-d H:i:s', $now),
        ];

        if ('fail' === $r['result']) {
            $fails              = (int) $row->fail_count + 1;
            $data['fail_count'] = min(255, $fails);
            if (empty($row->first_failure)) {
                $data['first_failure'] = gmdate('Y-m-d H:i:s', $now);
            }
            if ($fails >= 2) {
                $data['status']     = 'broken';
                $data['next_check'] = gmdate('Y-m-d H:i:s', $now + 3 * DAY_IN_SECONDS);
            } else {
                $data['status']     = 'suspect';
                $data['next_check'] = gmdate('Y-m-d H:i:s', $now + 30 * MINUTE_IN_SECONDS);
            }
        } else {
            $data['fail_count']    = 0;
            $data['first_failure'] = null;
            $data['status']        = $r['result'];
            $data['next_check']    = gmdate('Y-m-d H:i:s', $now + $recheck);
        }
        Relinkly_Links::update((int) $row->id, $data);
        return $data['status'];
    }

    /**
     * Request a URL, following redirects by hand so the final address is known.
     *
     * @param string $url Absolute URL.
     * @return array result (ok|redirect|fail|unverifiable), code, final_url, error, ms.
     */
    public static function check($url) {
        $start   = microtime(true);
        $current = $url;
        $method  = 'HEAD';
        $code    = 0;
        $error   = '';
        $hops    = 0;
        $args    = [
            'timeout'     => (int) Relinkly_Settings::get('timeout'),
            'redirection' => 0,
            'user-agent'  => 'Mozilla/5.0 (compatible; Relinkly/' . RELINKLY_VERSION . '; +' . home_url('/') . ')',
            'headers'     => [
                'Accept'          => 'text/html,application/xhtml+xml,application/xml;q=0.9,image/*,*/*;q=0.8',
                'Accept-Language' => 'en;q=0.8, *;q=0.5',
            ],
            'limit_response_size' => 65536,
        ];
        $args = (array) apply_filters('relinkly_request_args', $args, $url);

        while (true) {
            $args['method'] = $method;
            $res            = wp_safe_remote_request($current, $args);

            if (is_wp_error($res)) {
                if ('HEAD' === $method && false === stripos($res->get_error_message(), 'timed out')) {
                    // Some servers drop HEAD requests; try a real GET once.
                    $method = 'GET';
                    continue;
                }
                $error = $res->get_error_message();
                $code  = 0;
                break;
            }

            $code = (int) wp_remote_retrieve_response_code($res);

            if ($code >= 300 && $code < 400) {
                $location = wp_remote_retrieve_header($res, 'location');
                if (is_array($location)) {
                    $location = end($location);
                }
                if (!$location || $hops >= self::MAX_REDIRECTS) {
                    $error = $location ? __('Too many redirects.', 'relinkly') : __('Redirect without a target address.', 'relinkly');
                    break;
                }
                $next = WP_Http::make_absolute_url((string) $location, $current);
                if ($next === $current) {
                    $error = __('The page redirects to itself.', 'relinkly');
                    break;
                }
                $current = $next;
                ++$hops;
                $method = 'HEAD';
                continue;
            }

            // Many servers answer HEAD wrongly (403/404/405/5xx) but GET correctly.
            if ('HEAD' === $method && ($code >= 400 || 0 === $code)) {
                $method = 'GET';
                continue;
            }
            break;
        }

        $ms     = (int) round((microtime(true) - $start) * 1000);
        $result = self::classify($code, $error);

        // wp_safe_remote_request() refuses hosts it cannot resolve or that point to a private network.
        if (0 === $code && false !== stripos($error, 'valid URL')) {
            $host = Relinkly_Url::host($current);
            if ($host && !filter_var($host, FILTER_VALIDATE_IP) && gethostbyname($host) === $host) {
                $result = 'fail';
                $error  = __('The domain could not be found (DNS).', 'relinkly');
            } else {
                $result = 'unverifiable';
                $error  = __('The address points to a private or reserved network, so it was not checked.', 'relinkly');
            }
        }

        // A redirect to a login screen means "you need to log in", not a moved page.
        if ($hops > 0 && 'ok' === $result && preg_match('#wp-login\.php|[?&]redirect_to=|/login/?(\?|$)#i', $current)) {
            return [
                'result'    => 'ok',
                'code'      => $code,
                'final_url' => '',
                'error'     => __('Redirects to a login page.', 'relinkly'),
                'ms'        => (int) $ms,
            ];
        }
        $final  = '';
        if ($hops > 0 && 'ok' === $result) {
            $result = 'redirect';
            $final  = $current;
        } elseif ($hops > 0) {
            $final = $current;
        }
        if (false !== stripos($error, 'timed out')) {
            /* translators: %d: seconds. */
            $error = sprintf(__('No response within %d seconds (timeout).', 'relinkly'), (int) $args['timeout']);
        } elseif (preg_match('/cURL error 6\b|Could not resolve host/i', $error)) {
            $error = __('The domain could not be found (DNS).', 'relinkly');
        } elseif (preg_match('/cURL error (35|51|60)\b|SSL/i', $error)) {
            $error = __('SSL certificate problem on the linked site.', 'relinkly') . ' (' . $error . ')';
        }
        if ('' === $error && 'fail' === $result) {
            $error = self::describe($code);
        }
        if ('unverifiable' === $result && '' === $error) {
            $error = self::describe($code);
        }

        return [
            'result'    => $result,
            'code'      => $code,
            'final_url' => $final,
            'error'     => $error,
            'ms'        => $ms,
        ];
    }

    /**
     * @param int    $code  HTTP status (0 = no response).
     * @param string $error Transport error.
     * @return string ok|fail|unverifiable
     */
    public static function classify($code, $error) {
        if (0 === $code) {
            return 'fail';
        }
        if ($code >= 200 && $code < 300) {
            return 'ok';
        }
        // Login walls, bot protection and rate limits: the page may well work for people.
        if (in_array($code, [401, 403, 406, 429, 999], true)) {
            return 'unverifiable';
        }
        if ($code >= 300 && $code < 400) {
            return 'fail';
        }
        return 'fail';
    }

    public static function describe($code) {
        $map = [
            0   => __('No response from the server.', 'relinkly'),
            400 => __('Bad request (400).', 'relinkly'),
            401 => __('Login required (401).', 'relinkly'),
            403 => __('The site refused automated checks (403). Open the link to verify it.', 'relinkly'),
            404 => __('Page not found (404).', 'relinkly'),
            406 => __('The site refused automated checks (406).', 'relinkly'),
            410 => __('Page removed permanently (410).', 'relinkly'),
            429 => __('Too many requests (429). The site limits automated checks.', 'relinkly'),
            500 => __('Server error (500).', 'relinkly'),
            502 => __('Bad gateway (502).', 'relinkly'),
            503 => __('Service unavailable (503).', 'relinkly'),
            504 => __('Gateway timeout (504).', 'relinkly'),
            999 => __('The site refused automated checks (999).', 'relinkly'),
        ];
        if (isset($map[$code])) {
            return $map[$code];
        }
        /* translators: %d: HTTP status code. */
        return sprintf(__('HTTP status %d.', 'relinkly'), (int) $code);
    }
}
