# matova-hbook-api

## Data retention (decided by Security & Privacy, 18 Dec 2026)

| Data | Rule | Where |
|---|---|---|
| `wp_mha_audit` | Rows older than 365 days are deleted by a daily WP-cron purge (batched). `before_json`/`after_json` are kept until then. | `MHA_Store::retention_purge()` |
| `wp_mha_idempotency` | Rows older than 48 h are deleted by the same purge. A retry with a key older than 48 h runs as a new request. | same |
| `mha_testguard_log` | At most 50 entries. Mail entries hold the time, a sha256 of each recipient's domain and the subject only when it is the plugin's own probe subject; never addresses or guest names. | `MHA_TestGuard::record()` |

The purge ships **switched off**: it runs only when the option `mha_retention_purge` is exactly `on`. Turning it on deletes
existing data, which needs the owner's yes first.

Known gap: there is no GDPR erasure hook yet, so an erased guest's `before_json`/`after_json` in `wp_mha_audit` stay
until the 365-day purge. Replacing them with `{"erased":true}` needs an erasure entry point that does not exist today.
