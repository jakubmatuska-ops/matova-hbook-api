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
 * Record-only means: status confirmed, nothing paid in HBook, and the guest's e-mail and phone are NOT stored on the
 * HBook customer (only in the staff comment). HBook's own and scheduled e-mails can then never reach the guest, so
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
    const STALE_FEED  = 1800;                    // alert when no successful pull for 30 minutes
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
                    $r = self::apply($item);
                    $sum[$r] = ($sum[$r] ?? 0) + 1;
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
        $url .= (strpos($url, '?') === false ? '?' : '&') . 'limit=100' . ($cursor !== '' ? '&since=' . rawurlencode($cursor) : '');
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

    /** @return string one of created|cancelled|skipped|failed|would */
    public static function apply($item) {
        $v = self::validate($item);
        if (is_wp_error($v)) {
            $ref = is_array($item) && isset($item['reference']) && is_scalar($item['reference']) ? (string) $item['reference'] : '(no reference)';
            self::fail($ref, 'invalid feed item: ' . $v->get_error_message());
            return 'failed';
        }
        $map = self::map_get($v['reference']);

        // Stale or repeated delivery: nothing to do.
        if ($map && strcmp($v['updated_at'], (string) $map['updated_at']) <= 0) { return 'skipped'; }

        if ($v['status'] === 'cancelled') {
            if (!$map || empty($map['resa_id'])) {          // never recorded in HBook: just remember it
                if (self::mode() === 'live') { self::map_put($v, 0, 'cancelled'); }
                self::clear_failure($v['reference']);
                return 'skipped';
            }
            if ($map['status'] === 'cancelled') { if (self::mode() === 'live') { self::map_put($v, (int) $map['resa_id'], 'cancelled'); } return 'skipped'; }
            if (self::mode() === 'dry_run') { return 'would'; }
            $r = self::writer()->cancel((int) $map['resa_id']);
            if (is_wp_error($r)) { self::fail($v['reference'], 'HBook refused the cancellation of reservation #' . (int) $map['resa_id'] . ': ' . $r->get_error_message()); return 'failed'; }
            self::map_put($v, (int) $map['resa_id'], 'cancelled');
            self::clear_failure($v['reference']);
            return 'cancelled';
        }

        // Confirmed.
        if ($map && !empty($map['resa_id'])) {
            if ($map['check_in'] !== $v['check_in'] || $map['check_out'] !== $v['check_out'] || (int) $map['accom_id'] !== $v['accom_id']) {
                self::fail($v['reference'], 'Changed in Cloud (dates or unit). Update HBook reservation #' . (int) $map['resa_id'] . ' by hand.');
                if (self::mode() === 'live') { self::map_put($v, (int) $map['resa_id'], 'confirmed', $map); }
                return 'failed';
            }
            if (self::mode() === 'live') { self::map_put($v, (int) $map['resa_id'], 'confirmed'); }
            return 'skipped';
        }
        if (self::mode() === 'dry_run') { return 'would'; }
        $r = self::writer()->create(self::hbook_payload($v));
        if (is_wp_error($r) || !is_array($r) || empty($r['id'])) {
            $why = is_wp_error($r) ? $r->get_error_message() : 'no reservation id returned';
            self::fail($v['reference'], 'HBook refused the record: ' . $why);
            return 'failed';
        }
        self::map_put($v, (int) $r['id'], 'confirmed');
        self::clear_failure($v['reference']);
        return 'created';
    }

    /** Strict feed item check; returns the normalised item or WP_Error. */
    public static function validate($item) {
        if (!is_array($item)) { return new WP_Error('bad', 'not an object'); }
        $ref = isset($item['reference']) && is_scalar($item['reference']) ? trim((string) $item['reference']) : '';
        if ($ref === '' || strlen($ref) > 64 || !preg_match('/^[A-Za-z0-9._:-]+$/', $ref)) { return new WP_Error('bad', 'reference'); }
        $status = isset($item['status']) ? (string) $item['status'] : '';
        if (!in_array($status, ['confirmed', 'cancelled'], true)) { return new WP_Error('bad', 'status'); }
        $d = '/^\d{4}-\d{2}-\d{2}$/';
        $ci = isset($item['check_in']) ? (string) $item['check_in'] : '';
        $co = isset($item['check_out']) ? (string) $item['check_out'] : '';
        if (!preg_match($d, $ci) || !preg_match($d, $co) || strcmp($co, $ci) <= 0) { return new WP_Error('bad', 'dates'); }
        $accom = isset($item['hbook_accom_id']) ? (int) $item['hbook_accom_id'] : 0;
        if ($accom < 1) { return new WP_Error('bad', 'hbook_accom_id'); }
        $num = isset($item['hbook_accom_num']) && $item['hbook_accom_num'] !== null ? (int) $item['hbook_accom_num'] : 0;
        $updated = isset($item['updated_at']) && is_scalar($item['updated_at']) ? (string) $item['updated_at'] : '';
        if ($updated === '') { return new WP_Error('bad', 'updated_at'); }
        $g = isset($item['guest']) && is_array($item['guest']) ? $item['guest'] : [];
        $adults = isset($item['adults']) ? max(1, (int) $item['adults']) : (isset($item['guests']) ? max(1, (int) $item['guests']) : 1);
        return [
            'reference'  => $ref,
            'status'     => $status,
            'check_in'   => $ci,
            'check_out'  => $co,
            'accom_id'   => $accom,
            'accom_num'  => $num,
            'adults'     => $adults,
            'children'   => isset($item['children']) ? max(0, (int) $item['children']) : 0,
            'updated_at' => $updated,
            'first_name' => isset($g['first_name']) ? sanitize_text_field((string) $g['first_name']) : '',
            'last_name'  => isset($g['last_name']) ? sanitize_text_field((string) $g['last_name']) : '',
            'email'      => isset($g['email']) ? sanitize_text_field((string) $g['email']) : '',
            'phone'      => isset($g['phone']) ? sanitize_text_field((string) $g['phone']) : '',
            'total'      => isset($item['total_minor']) ? (int) $item['total_minor'] : (isset($item['total']) ? (int) round(((float) $item['total']) * 100) : 0),
            'currency'   => isset($item['currency']) ? strtoupper(substr(sanitize_text_field((string) $item['currency']), 0, 3)) : 'CZK',
        ];
    }

    /** The HBook record for a confirmed Cloud booking: confirmed, nothing paid, no e-mail/phone on the customer. */
    public static function hbook_payload(array $v) {
        $total = $v['total'] / 100;
        $comment = 'MATOVA Cloud booking ' . $v['reference'] . ' (paid and confirmed in MATOVA Cloud; HBook record only).'
            . "\n" . 'Guest e-mail: ' . ($v['email'] !== '' ? $v['email'] : '-') . "\n" . 'Guest phone: ' . ($v['phone'] !== '' ? $v['phone'] : '-')
            . "\n" . 'Total in Cloud: ' . number_format($total, 2, '.', '') . ' ' . $v['currency'];
        return [
            'check_in'      => $v['check_in'],
            'check_out'     => $v['check_out'],
            'accom_id'      => $v['accom_id'],
            'accom_num'     => $v['accom_num'],
            'adults'        => $v['adults'],
            'children'      => $v['children'],
            'status'        => 'confirmed',
            'price'         => $total,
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
        };
    }

    /* ------------------------------------------------------------------ mapping */

    private static function map_key($ref) { return self::MAP_PREFIX . sha1($ref); }

    public static function map_get($ref) {
        $m = get_option(self::map_key($ref), null);
        return is_array($m) && ($m['reference'] ?? '') === $ref ? $m : null;
    }

    private static function map_put(array $v, $resa_id, $status, $keep_dates_from = null) {
        $src = $keep_dates_from ?: $v; // a hand-fix pending: remember what HBook holds, not the new dates
        update_option(self::map_key($v['reference']), [
            'reference'  => $v['reference'],
            'resa_id'    => (int) $resa_id,
            'status'     => $status,
            'updated_at' => $v['updated_at'],
            'check_in'   => $src['check_in'],
            'check_out'  => $src['check_out'],
            'accom_id'   => (int) $src['accom_id'],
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
            self::fail('feed', 'No successful pull from MATOVA Cloud for over 30 minutes. New Cloud bookings may be missing from HBook.');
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
