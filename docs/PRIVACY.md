# Privacy

## Table of contents

- [What is stored](#what-is-stored)
- [What is never stored](#what-is-never-stored)
- [The address hash](#the-address-hash)
- [Retention](#retention)
- [Events and logs](#events-and-logs)
- [Data subject requests](#data-subject-requests)

## What is stored

| Field | Content |
| --- | --- |
| `ip_prefix_hash` | 32 hex of HMAC-SHA256 of the client's /24 (IPv4) or /48 (IPv6) network, keyed per month |
| `key_epoch` | the month of the key (`YYYYMM`) |
| `ua_hash` | HMAC-SHA256 of the User-Agent with the same monthly key (rows of different months cannot be linked by it) |
| `ua_excerpt` | first 256 bytes of the User-Agent, only for bot classes (`verified_bot`, `spoofed_bot`, `declared_bot`, `attributed_agent`); `privacy.store_ua_excerpt: false` disables it |
| `tenant_ref` | the tenant reference from your resolver |
| `route_name`, `correlation_id` | route and correlation id of the request |
| verdict and decision | class, operator, entry, purpose, band, evidence codes, action, would-be action, reason, rule reference |
| `reference` | the 10-character reference of the 403 page, derived from the random tail of the decision id (0.2) |

Aggregates hold no hash, only counts per day, zone, tenant, class, operator, purpose and actions.

The admin pages (0.2) show these rows to `security.access_roles` holders, with the prefix hash cut to 8 hex characters,
without the User-Agent hash, and the excerpt only for bot classes.

Allow entries (0.2, `allowlist.database`) hold the kind, the value (an operator id or a network; for a prefix entry
only the HMAC of its /24 or /48 under `allowlist.prefix_key_secret`), the zone, the tenant, the reason, the expiry and
the actor of the creation and the revoke (the signed-in user's identifier or `cli:<user>`). The pages show 8 hex
characters of a prefix hash. Do not put personal data in the reason.

The audit trail of policy changes holds the actor, the action, the subject id and the before / after codes; no
address.

The challenge (0.2) stores nothing on the server. The pass cookie `__Host-aig_pass` holds the zones, the expiry, the
key id and an HMAC over those and the SHA-256 hashes of the client's /24 or /48 and of the User-Agent; it holds no
address and no identifier, and expires after `challenge.pass_ttl` (30 minutes by default). It is strictly necessary
for the protection the visitor asked to pass. The verify rate limit keeps a counter per keyed hash of the network in
the cache pool for one minute.

## What is never stored

The client address, the full path or query string, cookies, authorization headers, request bodies and the user
identity. Request headers reach detectors only through an allowlist.

## The address hash

`key = HMAC-SHA256("nowo-ai-guard/ip-prefix/v1/" . YYYYMM, privacy.ip_hash_secret)`;
`ip_prefix_hash = substr(HMAC-SHA256(prefix, key), 0, 32)`. The prefix (not the address) groups a network; the
monthly key means rows of different months cannot be linked, and nobody without the secret can test an address
against a hash. Keep `ip_hash_secret` in the environment; rotating it starts new series.

## Retention

| Data | Default | Setting |
| --- | --- | --- |
| Decision rows | 30 days | `retention.decisions_days` (1..365) |
| Daily aggregates | 400 days | `retention.aggregates_days` (1..3650) |
| Sync history | newest 50 per source | `retention.catalog_states_per_source` |
| Expired and revoked allow entries | 90 days after expiry or revoke | `retention.allow_entries_days` (1..365) |

`nowo:ai-guard:purge` deletes in chunks; schedule it daily.

## Events and logs

Events carry ids, codes and the tenant-free decision summary; no address, hash or User-Agent. Log messages are static
with codes in the context. `AiPolicyChanged` and the audit sink carry the actor identifier: the audit trail keeps it
as long as your audit retention does.

## Data subject requests

Rows are not linkable to a person: no address, no user id, a monthly-keyed prefix hash. If your organisation still
needs to erase a tenant's data, delete the rows of its `tenant_ref` from both tables.
