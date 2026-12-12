<?php
/**
 * MATOVA Cloud → HBook record-only hand-off for the parallel period (CLD-572, 2.6.0).
 *
 * The resort site PULLS its own website bookings from MATOVA Cloud's per-property feed and records each one in
 * HBook as a record-only reservation, so HBook stays a complete fallback. Cloud never calls HBook.
 *
 * Off unless ALL of these hold:
 *   - wp-config defines MATOVA_CLOUD_FEED_URL (https) and MATOVA_CLOUD_FEED_KEY (per-property read key);
 *   - option mha_write_mode['cloud_pull'] is explicitly 'dry_run' or 'live' (the 'default' mode never applies).
 *
 * Record-only means: status confirmed, nothing paid in HBook, and the guest's e-mail and phone are never read from the
 * feed nor stored anywhere in HBook (S&P MED, 12 Dec: contact stays in Cloud; the comment says "Kontakt v MATOVA Cloud"). HBook's own and scheduled e-mails can then never reach the guest, so
 * there is no second confirmation. Each Cloud reference maps to exactly one HBook reservation (own option per
 * reference). The mapping is written only by this module, never from request input, so no caller can make a
 * reservation look like Cloud's. Changes of dates or units are not applied automatically: staff are alerted.
 * Cancellations cancel the mapped HBook reservation. Any failure alerts staff at once by e-mail and in wp-admin;
 * the Cloud booking and the guest are never affected.
 */
class MHA_Cloud_Pull {

    const CRON_HOOK   = 'mha_cloud_pull';
    const SCHEDULE    = 'mha_every_5_min';
    const OPT_CURSOR  = 'mha_cloud_cursor';
    const OPT_LAST_OK = 'mha_cloud_last_ok';
    const OPT_FAILED  = 'mha_cloud_failed';      // [reference => [reason, at, alerted]]
    const OPT_LOCK    = 'mha_cloud_pull_lock';
    const MAP_PREFIX  = 'mha_cloud_ref_';        // + sha1(reference) => [reference, resa_id, updated_at, status, ...]
    const LOCK_TTL    = 300;
    const STALE_FEED  = 900;                     // alert when no successful pull for 15 minutes (Cloud-agreed backstop)
    const MAX_UNITS   = 20;
    const MAX_PAGES   = 20;

    /** Test seams: fetcher(url, headers) → [http_code, body]; writer = object with create(array), cancel(int); mailer(to, subject, body). */
    public static $fetcher = null;
    public static $writer  = null;
    public static $mailer  = null;
    public static $now     = null;

    public static function boot() {
        add_filter('cron_schedules', function ($s) {
            $s[self::SCHEDULE] = ['interval' => 300, 'display' => 'Every 5 minutes (MATOVA Cloud pull)'];
            return $s;
        });
        add_action(self::CRON_HOOK, [__CLASS__, 'run']);
        add_action('init', [__CLASS__, 'ensure_schedule']);
        add_action('admin_notices', [__CLASS__, 'admin_notice']);
    }

    /* ------------------------------------------------------------------ config */

    public static function mode() {
        $modes = get_option('mha_write_mode', []);
        $m = (is_array($modes) && isset($modes['cloud_pull'])) ? $modes['cloud_pull'] : 'off';
        return in_array($m, ['dry_run', 'live'], true) ? $m : 'off';
    }

    public static function configured() {
        return defined('MATOVA_CLOUD_FEED_URL') && defined('MATOVA_CLOUD_FEED_KEY')
            && strpos((string) MATOVA_CLOUD_FEED_URL, 'https://') === 0 && strlen((string) MATOVA_CLOUD_FEED_KEY) >= 24;
    }

    public static function enabled() { return self::configured() && self::mode() !== 'off'; }

    public static function ensure_schedule() {
        if (!function_exists('wp_next_scheduled')) { return; }
        $next = wp_next_scheduled(self::CRON_HOOK);
        if (self::enabled() && !$next) {
            wp_schedule_event(time() + 60, self::SCHEDULE, self::CRON_HOOK);
        } elseif (!self::enabled() && $next) {
            wp_clear_scheduled_hook(self::CRON_HOOK);
        }
    }

    private static function now() { return self::$now !== null ? (int) self::$now : time(); }

    /* ------------------------------------------------------------------ run */

    /** One pull: every page since the cursor. Returns a summary array (counts only). */
    public static function run() {
        $sum = ['mode' => self::mode(), 'pages' => 0, 'created' => 0, 'cancelled' => 0, 'skipped' => 0, 'failed' => 0, 'would' => 0];
        if (!self::enabled()) { $sum['mode'] = 'off'; return $sum; }
        if (!self::lock()) { $sum['busy'] = true; return $sum; }
        try {
            $cursor = (string) get_option(self::OPT_CURSOR, '');
            for ($page = 0; $page < self::MAX_PAGES; $page++) {
                $res = self::fetch_page($cursor);
                if (is_wp_error($res)) {
                    $sum['error'] = $res->get_error_code();
                    break;
                }
                $sum['pages']++;
                foreach ($res['items'] as $item) {
                    foreach (self::apply($item) as $r) { $sum[$r] = ($sum[$r] ?? 0) + 1; }
                }
                if (self::mode() === 'live' && $res['next_cursor'] !== '') {
                    $cursor = $res['next_cursor'];
                    update_option(self::OPT_CURSOR, $cursor, false);
                }
                if (empty($res['has_more'])) { break; }
            }
            if (!isset($sum['error'])) { update_option(self::OPT_LAST_OK, self::now(), false); }
            self::check_stale();
            return $sum;
        } finally {
            self::unlock();
        }
    }

    private static function lock() {
        $at = (int) get_option(self::OPT_LOCK, 0);
        if ($at && (self::now() - $at) < self::LOCK_TTL) { return false; }
        if ($at) { delete_option(self::OPT_LOCK); }
        return add_option(self::OPT_LOCK, self::now(), '', 'no') !== false;
    }

    private static function unlock() { delete_option(self::OPT_LOCK); }

    private static function fetch_page($cursor) {
        $url = rtrim((string) MATOVA_CLOUD_FEED_URL, '?&');
        $url .= (strpos($url, '?') === false ? '?' : '&') . 'limit=100' . ($cursor !== '' ? '&cursor=' . rawurlencode($cursor) : '');
        $headers = ['Authorization' => 'Bearer ' . MATOVA_CLOUD_FEED_KEY, 'Accept' => 'application/json'];
        if (self::$fetcher) {
            list($code, $body) = call_user_func(self::$fetcher, $url, $headers);
        } else {
            $r = wp_remote_get($url, ['headers' => $headers, 'timeout' => 15, 'redirection' => 0]);
            if (is_wp_error($r)) { return new WP_Error('feed_unreachable', 'Cloud feed unreachable.'); }
            $code = (int) wp_remote_retrieve_response_code($r);
            $body = (string) wp_remote_retrieve_body($r);
        }
        if ((int) $code !== 200) { return new WP_Error('feed_http_' . (int) $code, 'Cloud feed answered HTTP ' . (int) $code . '.'); }
        $d = json_decode((string) $body, true);
        if (!is_array($d) || !isset($d['items']) || !is_array($d['items'])) { return new WP_Error('feed_bad_body', 'Cloud feed body is not the agreed shape.'); }
        return [
            'items'       => $d['items'],
            'next_cursor' => isset($d['next_cursor']) && is_scalar($d['next_cursor']) ? (string) $d['next_cursor'] : '',
            'has_more'    => !empty($d['has_more']),
        ];
    }

    /* ------------------------------------------------------------------ one item */

    /**
     * One feed item → one HBook record per unit (key: reference#index).
     * @return string[] per unit: created|cancelled|skipped|failed|would
     */
    public static function apply($item) {
        $v = self::validate($item);
        if (is_wp_error($v)) {
            $ref = is_array($item) && isset($item['reference']) && is_scalar($item['reference']) ? (string) $item['reference'] : '(no reference)';
            if (!preg_match('/^[A-Za-z0-9._:-]{1,64}$/', $ref)) { $ref = '(invalid reference)'; }
            self::fail($ref, 'Invalid feed item (' . $v->get_error_message() . ').');
            return ['failed'];
        }
        $out = [];
        foreach ($v['units'] as $i => $u) { $out[] = self::apply_unit($v, $u, $i); }
        // A unit that disappeared in a newer version: never removed automatically.
        for ($i = count($v['units']); $i < self::MAX_UNITS; $i++) {
            $m = self::map_get(self::unit_key($v['reference'], $i));
            if (!$m) { break; }
            if ($m['status'] !== 'cancelled' && !empty($m['resa_id']) && $v['version'] > (int) $m['version']) {
                self::fail(self::unit_key($v['reference'], $i), 'Unit removed from the booking in Cloud. Cancel HBook reservation #' . (int) $m['resa_id'] . ' by hand if right.');
                $out[] = 'failed';
            }
        }
        return $out;
    }

    /** Fixed-vocabulary error code for alerts (never the upstream message). */
    private static function code($e) {
        $c = is_wp_error($e) ? (string) $e->get_error_code() : 'error';
        return preg_match('/^[a-z0-9_]{1,40}$/', $c) ? $c : 'error';
    }

    private static function name_hash(array $v) { return sha1($v['first_name'] . "\x1f" . $v['last_name']); }

    private static function unit_key($ref, $i) { return $ref . '#' . (int) $i; }

    private static function apply_unit(array $v, array $u, $i) {
        $key = self::unit_key($v['reference'], $i);
        $map = self::map_get($key);
        $live = self::mode() === 'live';

        // Stale or repeated delivery: nothing to do.
        if ($map && $v['version'] <= (int) $map['version']) { return 'skipped'; }

        // A booking that left the property and came back (confirmed after our cancel): record it afresh; the old
        // HBook reservation stays cancelled (and keeps its blanked name).
        if ($map && $map['status'] === 'cancelled' && $v['status'] === 'confirmed') {
            $map = null;
        }

        // Name changed in Cloud (GDPR erasure → 'Erased guest #…', or '' when the booking left the property):
        // HBook must not keep the old name. Applied AFTER the status change, so a cancellation never waits on it
        // (S&P, 12 Dec). The mapping keeps only a hash of the name, never the name itself.
        $rename = $map && !empty($map['resa_id']) && ($map['name_hash'] ?? '') !== self::name_hash($v);
        $out = self::apply_status($key, $v, $u, $i, $map, $live);
        if ($rename && $live) {
            $r = self::writer()->rename((int) $map['resa_id'], $v['first_name'], $v['last_name']);
            if (is_wp_error($r)) {
                // Keep the old hash so the next version retries; staff alerted with a fixed reason.
                $m = self::map_get($key);
                if ($m) { $m['name_hash'] = $map['name_hash'] ?? ''; update_option(self::map_key($key), $m, false); }
                self::fail($key, 'HBook refused the guest name update on reservation #' . (int) $map['resa_id'] . ' (' . self::code($r) . '). Replace the name in HBook by hand.');
                return $out === 'skipped' ? 'failed' : $out;
            }
        } elseif ($rename && $out === 'skipped') {
            return 'would';
        }
        return $out;
    }

    private static function apply_status($key, array $v, array $u, $i, $map, $live) {
        if ($v['status'] === 'cancelled') {
            if (!$map || empty($map['resa_id'])) {          // never recorded in HBook: just remember it
                if ($live) { self::map_put($key, $v, $u, 0, 'cancelled'); }
                self::clear_failure($key);
                return 'skipped';
            }
            if ($map['status'] === 'cancelled') { if ($live) { self::map_put($key, $v, $u, (int) $map['resa_id'], 'cancelled'); } return 'skipped'; }
            if (!$live) { return 'would'; }
            $r = self::writer()->cancel((int) $map['resa_id']);
            if (is_wp_error($r)) { self::fail($key, 'HBook refused the cancellation of reservation #' . (int) $map['resa_id'] . ' (' . self::code($r) . ').'); return 'failed'; }
            self::map_put($key, $v, $u, (int) $map['resa_id'], 'cancelled');
            self::clear_failure($key);
            return 'cancelled';
        }

        // Confirmed.
        if ($map && !empty($map['resa_id'])) {
            if ($map['check_in'] !== $v['check_in'] || $map['check_out'] !== $v['check_out'] || (int) $map['accom_id'] !== $u['accom_id']) {
                self::fail($key, 'Changed in Cloud (dates or unit). Update HBook reservation #' . (int) $map['resa_id'] . ' by hand.');
                if ($live) { self::map_put($key, $v, $u, (int) $map['resa_id'], 'confirmed', $map); }
                return 'failed';
            }
            if ($live) { self::map_put($key, $v, $u, (int) $map['resa_id'], 'confirmed'); }
            return 'skipped';
        }
        if (!$live) { return 'would'; }
        $r = self::writer()->create(self::hbook_payload($v, $u, $i));
        if (is_wp_error($r) || !is_array($r) || empty($r['id'])) {
            self::fail($key, 'HBook refused the record (' . (is_wp_error($r) ? self::code($r) : 'no_id') . '). Enter it in HBook by hand.');
            return 'failed';
        }
        self::map_put($key, $v, $u, (int) $r['id'], 'confirmed');
        self::clear_failure($key);
        return 'created';
    }

    /** Strict feed item check (contract accepted by Cloud 12 Dec); returns the normalised item or WP_Error. */
    public static function validate($item) {
        if (!is_array($item)) { return new WP_Error('bad', 'not an object'); }
        $ref = isset($item['reference']) && is_scalar($item['reference']) ? trim((string) $item['reference']) : '';
        if ($ref === '' || strlen($ref) > 64 || !preg_match('/^[A-Za-z0-9._:-]+$/', $ref)) { return new WP_Error('bad', 'reference'); }
        $status = isset($item['status']) ? (string) $item['status'] : '';
        if (!in_array($status, ['confirmed', 'cancelled'], true)) { return new WP_Error('bad', 'status'); }
        $version = isset($item['version']) && is_numeric($item['version']) ? (int) $item['version'] : 0;
        if ($version < 1) { return new WP_Error('bad', 'version'); }
        $d = '/^\d{4}-\d{2}-\d{2}$/';
        $ci = isset($item['check_in']) ? (string) $item['check_in'] : '';
        $co = isset($item['check_out']) ? (string) $item['check_out'] : '';
        if (!preg_match($d, $ci) || !preg_match($d, $co) || strcmp($co, $ci) <= 0) { return new WP_Error('bad', 'dates'); }
        $units = [];
        $raw = isset($item['units']) && is_array($item['units']) ? array_values($item['units']) : [];
        if (!$raw || count($raw) > self::MAX_UNITS) { return new WP_Error('bad', 'units'); }
        foreach ($raw as $x) {
            $accom = is_array($x) && isset($x['hbook_accom_id']) ? (int) $x['hbook_accom_id'] : 0;
            if ($accom < 1) { return new WP_Error('bad', 'hbook_accom_id'); }
            $units[] = [
                'accom_id'  => $accom,
                'accom_num' => isset($x['hbook_accom_num']) && $x['hbook_accom_num'] !== null ? max(0, (int) $x['hbook_accom_num']) : 0,
                'adults'    => isset($x['adults']) ? max(1, (int) $x['adults']) : 1,
                'children'  => isset($x['children']) ? max(0, (int) $x['children']) : 0,
            ];
        }
        $g = isset($item['guest']) && is_array($item['guest']) ? $item['guest'] : [];
        $total = isset($item['total']) && is_numeric($item['total']) ? (int) $item['total'] : 0;
        return [
            'reference'  => $ref,
            'status'     => $status,
            'version'    => $version,
            'check_in'   => $ci,
            'check_out'  => $co,
            'units'      => $units,
            'first_name' => isset($g['first_name']) ? sanitize_text_field((string) $g['first_name']) : '',
            'last_name'  => isset($g['last_name']) ? sanitize_text_field((string) $g['last_name']) : '',
            'total'      => $total, // integer minor units
            'currency'   => isset($item['currency']) ? strtoupper(substr(sanitize_text_field((string) $item['currency']), 0, 3)) : 'CZK',
        ];
    }

    /** The HBook record for one unit of a confirmed Cloud booking: confirmed, nothing paid, no e-mail/phone on the customer. */
    public static function hbook_payload(array $v, array $u, $i = 0) {
        $n = count($v['units']);
        $total = $v['total'] / 100;
        $comment = 'MATOVA Cloud booking ' . $v['reference'] . ($n > 1 ? ' (unit ' . ((int) $i + 1) . ' of ' . $n . ')' : '')
            . ' (paid and confirmed in MATOVA Cloud; HBook record only). Kontakt v MATOVA Cloud.'
            . "\n" . 'Total in Cloud (whole booking): ' . number_format($total, 2, '.', '') . ' ' . $v['currency'];
        return [
            'check_in'      => $v['check_in'],
            'check_out'     => $v['check_out'],
            'accom_id'      => $u['accom_id'],
            'accom_num'     => $u['accom_num'],
            'adults'        => $u['adults'],
            'children'      => $u['children'],
            'status'        => 'confirmed',
            'price'         => (int) $i === 0 ? $total : 0, // the whole total on the first unit, so HBook's sums stay right
            'currency'      => $v['currency'],
            'origin'        => 'matova-cloud',
            'admin_comment' => $comment,
            // Name only: with no e-mail on the HBook customer, no HBook e-mail can reach the guest.
            'customer'      => ['first_name' => $v['first_name'], 'last_name' => $v['last_name']],
        ];
    }

    private static function writer() {
        if (self::$writer) { return self::$writer; }
        return new class {
            public function create(array $p) { return MHA_HBook::create_record_only($p); }
            public function cancel($id) { return MHA_HBook::cancel_record_only((int) $id); }
            public function rename($id, $first, $last) { return MHA_HBook::rename_record_only((int) $id, $first, $last); }
        };
    }

    /* ------------------------------------------------------------------ mapping */

    private static function map_key($key) { return self::MAP_PREFIX . sha1($key); }

    /** $key = reference#unit_index */
    public static function map_get($key) {
        $m = get_option(self::map_key($key), null);
        return is_array($m) && ($m['key'] ?? '') === $key ? $m : null;
    }

    private static function map_put($key, array $v, array $u, $resa_id, $status, $keep_dates_from = null) {
        // A hand-fix pending: remember what HBook holds, not the new dates.
        $ci = $keep_dates_from ? $keep_dates_from['check_in'] : $v['check_in'];
        $co = $keep_dates_from ? $keep_dates_from['check_out'] : $v['check_out'];
        $ac = $keep_dates_from ? (int) $keep_dates_from['accom_id'] : $u['accom_id'];
        update_option(self::map_key($key), [
            'key'       => $key,
            'resa_id'   => (int) $resa_id,
            'status'    => $status,
            'version'   => $v['version'],
            'check_in'  => $ci,
            'check_out' => $co,
            'accom_id'  => $ac,
            'name_hash' => self::name_hash($v),
        ], false);
    }

    /* ------------------------------------------------------------------ alerts */

    public static function failures() {
        $f = get_option(self::OPT_FAILED, []);
        return is_array($f) ? $f : [];
    }

    private static function fail($ref, $reason) {
        $f = self::failures();
        $first = !isset($f[$ref]) || $f[$ref]['reason'] !== $reason;
        $f[$ref] = ['reason' => $reason, 'at' => self::now(), 'alerted' => $first ? self::now() : ($f[$ref]['alerted'] ?? self::now())];
        update_option(self::OPT_FAILED, $f, false);
        if ($first) {
            self::alert('HBook did not record a MATOVA Cloud booking (' . $ref . ')',
                "The booking is safe in MATOVA Cloud; only the HBook copy is missing or out of date.\n\nBooking: {$ref}\nReason: {$reason}\n\nPlease enter or fix it in HBook by hand. This alert repeats only if the reason changes.");
        }
    }

    private static function clear_failure($ref) {
        $f = self::failures();
        if (isset($f[$ref])) { unset($f[$ref]); update_option(self::OPT_FAILED, $f, false); }
    }

    private static function check_stale() {
        $last = (int) get_option(self::OPT_LAST_OK, 0);
        if ($last && (self::now() - $last) > self::STALE_FEED) {
            self::fail('feed', 'No successful pull from MATOVA Cloud for over 15 minutes. New Cloud bookings may be missing from HBook.');
        } else {
            self::clear_failure('feed');
        }
    }

    private static function alert($subject, $body) {
        $to = get_option('hb_email_default_address');
        if (!$to || !is_email($to)) { $to = get_option('admin_email'); }
        if (!$to) { return; }
        if (self::$mailer) { call_user_func(self::$mailer, $to, $subject, $body); return; }
        if (function_exists('wp_mail')) { wp_mail($to, '[' . get_bloginfo('name') . '] ' . $subject, $body); }
    }

    public static function admin_notice() {
        if (!function_exists('current_user_can') || !current_user_can('manage_options')) { return; }
        $f = self::failures();
        if (!$f) { return; }
        echo '<div class="notice notice-error"><p><strong>MATOVA Cloud → HBook:</strong> ' . (int) count($f)
            . ' booking(s) need a hand fix in HBook.</p><ul>';
        foreach (array_slice($f, 0, 20, true) as $ref => $row) {
            echo '<li>' . esc_html($ref) . ': ' . esc_html($row['reason']) . '</li>';
        }
        echo '</ul></div>';
    }
}
