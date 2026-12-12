<?php
if (!defined('ABSPATH')) { exit; }

/**
 * Guests controller.
 *   GET   /guests/{id}   (read: id + name only; ?include=guest needs ops-write)
 *   PATCH /guests/{id}   (ops-write) — updates hb_customers.info via native method
 *
 * HBOOK-API-02 (2.4.2): a read key gets {id, first_name, last_name}. E-mail,
 * phone, address, the raw info JSON and nb_resa need ?include=guest AND a key
 * of scope ops-write or above; include=guest on a read key is 403.
 */
class MHA_Guests_Controller extends MHA_Controller {

    /** Guest fields the API accepts for update (mapped into hb_customers.info JSON). */
    const EDITABLE = ['first_name', 'last_name', 'phone', 'street', 'city', 'zip', 'country', 'email'];

    public function register() {
        register_rest_route($this->ns(), '/guests/(?P<id>\d+)', [
            [
                'methods'             => 'GET',
                'callback'            => [$this, 'show'],
                'permission_callback' => MHA_Auth::require_scope('read'),
            ],
            [
                'methods'             => 'PATCH',
                'callback'            => [$this, 'update'],
                'permission_callback' => MHA_Auth::require_scope('ops-write'),
            ],
        ]);
    }

    public function show(WP_REST_Request $req) {
        return $this->wrap(function () use ($req) {
            $id = (int) $req->get_param('id');
            $full = self::wants_contact($req);
            if ($full && !self::caller_may_see_contact()) {
                return new WP_Error('forbidden', 'include=guest needs a key of scope ops-write or above.', ['status' => 403]);
            }
            $cust = MHA_HBook::customer($id);
            if (!$cust) {
                return new WP_Error('not_found', 'Guest not found.', ['status' => 404]);
            }
            if (!$full) {
                $cust = ['id' => $cust['id'], 'first_name' => $cust['first_name'], 'last_name' => $cust['last_name']];
            }
            return MHA_Response::ok($cust, $this->resort_id(), 200, [
                'include'      => $full ? ['guest'] : [],
                'pii_included' => true,
                'pii_fields'   => $full
                    ? ['first_name', 'last_name', 'email', 'phone', 'street', 'city', 'zip', 'country', 'info']
                    : ['first_name', 'last_name'],
            ]);
        });
    }

    /** True when ?include= lists `guest`. */
    private static function wants_contact(WP_REST_Request $req) {
        $raw = $req->get_param('include');
        if (!is_string($raw) || $raw === '') { return false; }
        foreach (explode(',', $raw) as $tok) {
            if (trim(strtolower($tok)) === 'guest') { return true; }
        }
        return false;
    }

    /** Contact details need ops-write or above (HBOOK-API-02). No principal = no. */
    public static function caller_may_see_contact() {
        $ctx = MHA_Auth::context();
        return is_array($ctx) && MHA_Auth::scope_allows($ctx['scope'] ?? '', 'guest-contact');
    }

    /** Raw guest form data and staff comments (include=notes): ops-write or above, never sync. */
    public static function caller_may_see_notes() {
        $ctx = MHA_Auth::context();
        return is_array($ctx) && MHA_Auth::scope_allows($ctx['scope'] ?? '', 'ops-write');
    }

    public function update(WP_REST_Request $req) {
        $id = (int) $req->get_param('id');
        return $this->mutate(
            $req, 'PATCH /guests/{id}', 'customer', $id,
            function () use ($id) { return MHA_HBook::customer($id); },
            function () use ($req, $id) {
                if (!MHA_HBook::customer($id)) {
                    return new WP_Error('not_found', 'Guest not found.', ['status' => 404]);
                }
                $body = $req->get_json_params();
                if (!is_array($body)) { $body = $req->get_params(); }

                $fields = [];
                foreach (self::EDITABLE as $f) {
                    if (array_key_exists($f, $body) && is_scalar($body[$f])) {
                        $fields[$f] = trim((string) $body[$f]);
                    }
                }
                if (empty($fields)) {
                    return new WP_Error('bad_request', 'No updatable guest fields supplied.', ['status' => 400, 'allowed' => self::EDITABLE]);
                }
                if (isset($fields['email']) && $fields['email'] !== '' && !is_email($fields['email'])) {
                    return new WP_Error('bad_request', 'Invalid email.', ['status' => 400]);
                }
                return MHA_HBook::update_guest($id, $fields);
            }
        );
    }
}
