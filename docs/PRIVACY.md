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

Appeals (0.2, `appeals.enabled`) are the only place a visitor writes something. A row of `ai_guard_appeal` holds:

| Field | Content |
| --- | --- |
| `reference`, `decision_id` and the decision summary | the reference the visitor appealed and, when the decision row exists, its id, zone, tenant, class, operator, reason, rule and action |
| `ip_prefix_hash`, `key_epoch` | the monthly-keyed hash of the appellant's /24 or /48, as on a decision (the admin page compares it with the decision's) |
| `allow_key` | HMAC of the appellant's /24 or /48 under `allowlist.prefix_key_secret` (the key of the allow entry an approval may create, and of the status page) |
| `message` | the appellant's text, plain text, at most `appeals.message_max` characters; never rendered as HTML |
| `contact_email`, `contact_hash` | only with `appeals.collect_contact` (off by default, Q-AG2-6): the e-mail given, lower case, and its keyed hash (to find it on a data subject request) |
| review | state, the reviewer's identifier, the answer shown to the appellant, the allow entry created |

The form tells the visitor not to write personal details, and that only a keyed hash of the network is kept. The
appeal rate limits keep counters per keyed hash of the network and of the reference in the cache pool for an hour.

Reverse-DNS checks (0.2.1, `rdns.enabled`, off by default) are the one place a raw address is kept, because a reverse
lookup needs it:

| Data | Content | Kept |
| --- | --- | --- |
| `ai_guard_rdns_candidate` | the catalog entry id, the client address of a `declared_bot` claim of an entry checked by reverse DNS, its /24 or /64 network, the time first seen | until the next check, at most `rdns.candidate_ttl` (24 hours, the most allowed); the purge deletes older rows |
| `ai_guard_rdns_negative` | HMAC-SHA256 of the entry id and the address under `privacy.ip_hash_secret`, the entry id, the expiry | `rdns.negative_ttl` (1 hour by default) |
| ranges file, source `rdns:<entry>` | the verified crawler addresses and their verification time | `rdns.positive_ttl` (7 days by default), at most `rdns.max_verified_per_entry` per entry |

Only claims of such entries are captured (a User-Agent that names the crawler), never ordinary visitors, and only after
the response is sent; the address never goes into the Messenger message. A verified address belongs to the crawler's
operator network, as its reverse DNS proves.

With `decisions.store: dbal` the purge empties both tables while `rdns.enabled` is off, so turning the check off
leaves no address behind after the next daily purge.

The simulator page (0.2.1) stores nothing: no decision row, no aggregate, no event, no candidate.

## What is never stored

The client address (except the reverse-DNS candidates above), the full path or query string, cookies, authorization headers, request bodies and the user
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
| Unanswered appeals | closed as expired after 90 days, message and contact cleared | `retention.appeals_days` (1..365) |
| Reviewed and expired appeals | 90 days after the review or the expiry | `retention.appeals_days` |
| Reverse-DNS candidates | 24 hours at most | `rdns.candidate_ttl` (60..86400 seconds) |
| Reverse-DNS negatives | 1 hour | `rdns.negative_ttl` (60..86400 seconds) |
| Verified crawler addresses | 7 days | `rdns.positive_ttl` |

`nowo:ai-guard:purge` deletes in chunks; schedule it daily.

## Events and logs

Events carry ids, codes and the tenant-free decision summary; no address, hash or User-Agent. Log messages are static
with codes in the context. `AiPolicyChanged` and the audit sink carry the actor identifier: the audit trail keeps it
as long as your audit retention does.

## Data subject requests

Decision rows are not linkable to a person: no address, no user id, a monthly-keyed prefix hash. An appeal may be:
its message is the visitor's own text and, with `appeals.collect_contact`, it holds an e-mail. Use
`AiGuardPersonalDataInterface` or `nowo:ai-guard:personal-data` to count, export (JSON) or erase what the bundle holds:

- by contact e-mail (`--contact`): the appeals that gave it (the allow entries they created stay, detached from the
  appeal);
- by tenant (`--tenant`): its appeals, allow entries, decisions and daily aggregates. Then compile the allowlist
  snapshot on every node.

Without a contact e-mail an appeal can only be found by its reference (the visitor's 403 page shows it).
