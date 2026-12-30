# Security

## Table of contents

- [Scope](#scope)
- [Attack surface](#attack-surface)
- [Threat model](#threat-model)
- [Mitigations](#mitigations)
  - [Spoofing and the allowlist](#spoofing-and-the-allowlist)
  - [Client address](#client-address)
  - [Paths and hosts](#paths-and-hosts)
  - [Outbound downloads](#outbound-downloads)
  - [Feed poisoning](#feed-poisoning)
  - [Reverse DNS](#reverse-dns)
  - [Failure behaviour](#failure-behaviour)
  - [Exact identifiers](#exact-identifiers)
  - [Challenge and pass](#challenge-and-pass)
  - [Appeals](#appeals)
  - [Simulator](#simulator)
- [Secrets and cryptography](#secrets-and-cryptography)
- [Logging](#logging)
- [Permissions and exposure](#permissions-and-exposure)
- [Limits, DoS and timeouts](#limits-dos-and-timeouts)
- [CSRF and admin UI](#csrf-and-admin-ui)
- [Dependency and updates](#dependency-and-updates)
- [Residual risks](#residual-risks)
- [Release security checklist (12.4.1)](#release-security-checklist-1241)
- [Reporting](#reporting)

## Scope

AiGuardBundle 0.2: the request listener (classification and policy), the 403 responses, the catalog sync / import
commands (outbound HTTPS downloads), the DBAL stores, the console and the opt-in HTTP surfaces: the admin pages and
database allow entries, the challenge verify endpoint and the appeal form.

## Attack surface

| Surface | Input | Trust |
| --- | --- | --- |
| Every request in a zone | User-Agent, client address (via trusted proxies), method, host, path, allowlisted headers | hostile |
| Range feeds | JSON, SAIL (TOML subset) or CIDR text downloaded from the catalog's vendor URLs | third party |
| DNS answers (0.2.1, opt-in) | PTR, A and AAAA records from the configured resolvers, read by the sync and `rdns:verify` only | third party |
| Simulator page (0.2.1, opt-in) | User-Agent, address, method, host, path, route, headers typed by an admin | instance admins |
| `catalog:import` | a local file chosen by an operator | operator |
| Catalog data | the `ai-crawler-catalog` package (or `catalog.file`) | supply chain |
| Appeal form and status page (0.2, opt-in) | reference, link and form tokens, message, contact e-mail, proof of work | hostile |
| Admin review (0.2) | answer, allow entry choice, version | instance admins |
| Configuration and host ports | YAML and host services | trusted |

## Threat model

| Threat | Effect | Mitigation |
| --- | --- | --- |
| A scraper copies a search-engine or AI crawler User-Agent | bypass of allow rules | ranges verify the claim; spoofs are `spoofed_bot` and never allowlisted |
| Forged `X-Forwarded-For` | spoofing a verified address | only `Request::getClientIp()` with the host's trusted proxies; warning when XFF arrives without trusted proxies |
| Poisoned or hijacked range feed (broad networks) | crawlers from anywhere verified | https + host allowlist + DNS pinning + no redirects; /8 and /16 floor; change-ratio gate; previous ranges kept |
| Huge or slow feed | memory or time exhaustion in the sync | 1 MiB streaming cap, 10 s timeout, 50 000-prefix cap, JSON depth 8 |
| SSRF through a configured feed URL | requests to internal hosts | OutboundUrlGuard (private / reserved ranges refused, DNS pinned) and the host allowlist |
| Catastrophic regex in a User-Agent | CPU exhaustion | one compiled alternation of literal tokens with word boundaries; no user-supplied pattern at request time |
| Blocking real users on weak evidence | availability | evidence alone never blocks (`allow_evidence_block` and `authenticated` conditions refused until 0.4); observe mode default |
| Guard error | outage | fail open with an error log (fail closed only when the zone opts in) |
| Cached 403 served to humans | availability | `Cache-Control: no-store, private` |
| Linking stored rows to people | privacy | prefix hash with a monthly key, no address, see [PRIVACY.md](PRIVACY.md) |
| Appeal spam or flooding | queue and storage exhaustion, admin fatigue | signed link within the retention window, form token, single-use proof of work, hourly limits per network / reference / site, one open appeal per reference, `max_open`, message cap |
| Appeal as a reference oracle | learning which references exist or what they decided | the same page and status code for every reference; the status page shows only the visitor's own network's appeal and no decision data |
| Stored XSS through an appeal | admin session hijack | plain text (control and bidirectional characters removed), escaped output, never HTML or links |
| Appeal self-approval of a spoofed crawler | bypass | an approval never allows a spoofed claim; the entry is a /24 or /48 prefix with an expiry |

## Mitigations

### Spoofing and the allowlist

Verification needs the User-Agent token **and** an address inside the operator's published ranges. The allowlist and
tenant overrides are evaluated only for non-spoofed verdicts. Ranges older than `max_age_days` stop proving a spoof
(they become `declared_bot`) rather than verifying anything.

### Client address

The bundle never reads forwarding headers itself. Configure `framework.trusted_proxies`; the listener warns once per
process when `X-Forwarded-For` is present and no trusted proxy is configured. IPv4-mapped IPv6 addresses
(`::ffff:a.b.c.d`) are unmapped before any range check or hashing.

### Paths and hosts

Zone and exempt patterns see the percent-decoded path the router matches, so an encoded spelling (`/%6Bb/x`) cannot
reach a controller outside its zone. `route_globs` and `#[AiGuardZone]` follow the matched route and are the safer
choice. Host-matched zones need `framework.trusted_hosts`. Shared caches in front of the application bypass the guard
for cached responses.

### Outbound downloads

`GuardedRangesFetcher`: https only, host allowlist (`catalog.outbound.hosts`, default the catalog's hosts),
`OutboundUrlGuardInterface::httpClientOptions()` (DNS resolved once and pinned, private ranges refused),
`max_redirects: 0`, non-200 refused, streamed body capped at `max_bytes`. `catalog.outbound.enabled: false` disables
every download.

### Feed poisoning

`RangesParser` (strict JSON, depth 8, at most 50 000 prefixes, valid CIDR only) and `PlausibilityGate` (not empty, no
network broader than /8 or /16, prefix count and covered address space change within `max_change_ratio`, a first
downloaded feed covering at most a /6 of IPv4 or a /32 of IPv6; a manual import lifts only the first-feed cap). A
refused feed keeps the previous accepted ranges and is reported as `degraded`. An operator who has checked a vendor
expansion accepts it with `catalog:import --accept-change`, which skips only the change-ratio checks (parsing, the
empty check and the /8 or /16 floor stay).

The `sail_toml` and `cidr_text` formats (0.2.1, opt-in through `catalog.formats`) share the 1 MiB body cap, the
50 000 network cap and the gate. SAIL is read with a strict TOML subset (no inline tables, no multi-line strings,
duplicate keys refused, arrays two levels deep), and only the sets of an `exhaustive = true` service named like the
entry's tokens count, and a document without `[[services]]` is refused: a partial list never turns legitimate traffic
into `spoofed_bot`.

### Reverse DNS

Opt-in (`rdns.enabled`, 0.2.1). Lookups happen only in `catalog:sync` and `rdns:verify`, never on the request path;
the request only adds a candidate after the response is sent. Verification is forward-confirmed: the PTR name must end
with a catalog suffix at a label boundary (letters, digits and hyphens, at most 253 characters), and its A / AAAA
records must contain the address, so a PTR record controlled by the address owner alone proves nothing. At most 3
names per address; a run is bounded by `max_lookups` and `run_budget`, a lookup by `lookup_timeout`; the queue by
`max_candidates` (oldest dropped) and `max_candidates_per_network` per entry and /24 or /64, so one network cannot
evict the others; an address already listed or with a fresh negative is not written again. A failure, a timeout and a refusal all count as not verified and are remembered for
`negative_ttl` as an HMAC, so a flood of claims from one address costs one lookup per hour. The built-in client checks
the answer id, the echoed question, record lengths and bounds name compression (16 pointers, 255 bytes, 64 records),
and refuses a label that contains a dot. It reads the answer records of the asked type and class without matching
their owner name against the question or a CNAME chain: a wrong owner can only offer a name or an address that must
still pass the suffix check and the forward check against the operator's zone;
it talks DNS, not HTTP, so the outbound URL guard does not apply, and it only asks the resolvers of `rdns.nameservers`
(env-only) or `/etc/resolv.conf`. A verified address can only make a claim `verified_bot`; reverse DNS never makes a
request `spoofed_bot`. Raw candidate addresses are kept 24 hours at most.

### Failure behaviour

Every exception inside the guard is caught: the request is allowed and an error is logged (`fail_open`), unless the
zone is enforcing with `fail_closed: true` (`AIG_002`). When the runtime settings provider fails, the configured
values apply (zones, modes and `fail_closed` stay in force). A throwing event listener or a record that cannot be
built is logged and never changes the decision. Writing a decision after the response never affects it. A runtime
settings provider backed by a database must audit its own changes: the bundle trusts what it returns.

### Exact identifiers

Zone, tenant, class, operator, action and hash columns use binary collations on MySQL / MariaDB, so look-alike or
case-variant values never collapse into one aggregate.

### Challenge and pass

- The pass is `base64url("v1.<key id>.<zones>.<expiry>.<mac>")`, the MAC an HMAC-SHA256 under `challenge.secret`
  (env-only, at least 32 bytes: a shorter literal fails the build, a shorter environment value refuses to issue and
  accept passes) over a fixed label, the key id, the zones, the expiry and the SHA-256 of the client's /24 or /48
  and of the User-Agent. It is checked with `hash_equals`; a tampered, expired, unknown-key, malformed (over 2048
  bytes) or other-zone pass is ignored, and the request is challenged again.
- Replay outside the binding fails: another network or another User-Agent. Inside the same /24 or /48 with the same
  User-Agent a copied cookie works until it expires (Q-AG2-5); the cookie is `HttpOnly`, `Secure` and `__Host-`.
- The proof of work is verified by the proof-of-work form bundle (signature, expiry, profile, single use through its
  replay cache; the build requires the replay protection). Nothing is stored in the database.
- The verify endpoint is rate-limited for the whole site (600 per minute by default, counted first, so rotating
  networks does not get past it and at most that many counters are created a minute) and per client network (keyed
  hash, 30 per minute by default), 429 with `Retry-After`, accepts POST only, answers 400 for an unknown zone or a zone without the opt-in, and redirects only
  to a same-origin path (`/x`, never `//x`, `\`, a scheme, whitespace or control characters; anything else is `/`).
  It has no CSRF token: it is stateless, and a forged post can only give the visitor a pass of their own.
- A pass turns only `challenge` into `allow`: it never lifts a block. Verified bots are never challenged; spoofed
  claims are blocked instead. Interstitial and verify responses are `no-store, private` with `X-Robots-Tag: noindex`.
- Key rotation: `key_id` with `previous` (accepted until removed, never issued).

### Appeals

- The 403 and challenge pages link to `{appeals.path}/{reference}?t=<issued>.<mac>`: the MAC (HMAC-SHA256 under
  `allowlist.prefix_key_secret`, label `appeal-link`, 32 hex, `hash_equals`) covers the reference and the time the
  page was shown. The form opens only for a valid token not older than `retention.decisions_days` (and at most five
  minutes in the future), so a guessed reference without a page is refused (410) and old references expire.
- The form is public and starts no session. Its CSRF protection is a stateless token (label `appeal-form`) over the
  reference, the HMAC of the visitor's /24 or /48 and an expiry within the hour; a post from another network, another
  site (`Sec-Fetch-Site`, else `Origin`) or with an old token is refused (403). Then the proof of work (single use)
  and only then the submission. The per-network limit counts first, before any token is checked; the per-reference
  and per-site limits count only posts with a valid link, form token and proof of work, so junk posts from many
  networks cannot use up the site quota (keyed hashes, hourly sliding windows, 429 with `Retry-After`).
- Answers are `no-store, private`, `noindex` and `Referrer-Policy: no-referrer` (the link token never leaks to another
  site). The thank-you page is the same whether the reference exists, is new or was merged.
- The message is normalised to plain text (newlines kept; control, tab and bidirectional override characters
  removed) and capped (`message_max`); a post over eight times the cap is refused before it is scanned. Admin pages
  print it escaped inside `<pre>`; nothing is turned into a link. When the appellant's network is not the decision's,
  the approve form starts with "allow" unchecked, so a shared link does not silently allow the first poster's network.
- Review: deciding needs `security.manage_roles`, a CSRF token and the version shown; the appeal's tenant is checked
  per record. Approve and its allow entry are written in one database unit, then compiled and audited. The resolve is
  a compare-and-set (`version`, state `open`), so two admins cannot both decide an appeal.

### Simulator

Opt-in (`ui.simulator`, 0.2.1). The page needs `security.manage_roles` and a CSRF token (POST), validates every field
(address syntax, host name syntax, a path starting with `/` without control characters or spaces, a route name of
`[A-Za-z0-9_.-]`, at most 10 allowlisted headers) and answers `Cache-Control: no-store` and `X-Robots-Tag: noindex`. It
runs the classification in simulate mode: no decision row, aggregate, event, counter or reverse-DNS candidate is
written; the access check of the page is the only trace, as for every admin page. Every value it prints, the typed
User-Agent included, goes through Twig escaping.

## Secrets and cryptography

`privacy.ip_hash_secret` (env-only, default `kernel.secret`) keys HMAC-SHA256 with a monthly derived key. SHA-256 for
the User-Agent hash. `allowlist.prefix_key_secret` (env-only, default `kernel.secret`, at least 32 bytes: a shorter
literal fails the build, a shorter environment value refuses prefix entries) keys the HMAC-SHA256 of allowed prefixes,
so the database and the snapshot file never hold an address. `challenge.secret` and `challenge.previous` (env-only,
at least 32 bytes) sign the challenge passes and key the rate-limit counters. With appeals, `allowlist.prefix_key_secret`
also keys (under separate labels) the appeal links, the form tokens, the contact hashes and the appeal counters. No
other secret is handled.

## Logging

Static messages with codes in the context (`RANGES_TOO_BROAD`, source URL of the catalog, exception class); never an
address, a User-Agent or a feed body.

## Permissions and exposure

Without `ui.enabled`, without a zone that enables challenge and without `appeals.enabled` the bundle has no route, no
controller and no form. A zone with challenge adds the anonymous `POST challenge.path` verify endpoint (above);
appeals add the anonymous `GET|POST {appeals.path}/{reference}` and `GET .../status` pages (above) and, with the
pages, the appeal queue and review. `ui.enabled` adds the read-only GET pages under `ui.path_prefix` (overview,
decisions, decision, catalog, zones, zone, settings; the allowlist with `allowlist.database`, the appeal queue and
appeal page with appeals), each behind `AiGuardGuard` (house access pattern: checker, then the `nowo_ai_guard.access_check`
event; nobody signed in is denied unless `allow_unauthenticated`). The decision page checks a second time with the
decision's tenant. The pages never show a client address (none is stored), a full hash or the User-Agent hash; the
User-Agent excerpt only for bot classes. The console commands are for operators with shell access. `classify` neither
stores nor dispatches.

The change routes (new and revoked allow entries, zone mode, settings) need `security.manage_roles` on top of the page
access, are checked again with the tenant of the entry (and the tenant typed in the form), and accept POST only with a
CSRF token. A revoke or change shown at an older version or value is refused. The list pages (decisions, appeals,
allowlist) are checked with the filter's tenant and do not restrict their rows to the actor's tenants: right for
instance admins (Q-AG2-9); tenant-scoped admins need that filter first (see [ROADMAP.md](ROADMAP.md)). Every saved change is written to the
audit sink with its actor. Allow entries never allow a spoofed claim, cannot be wider than /8 or /16, and always
expire.

## Limits, DoS and timeouts

Request path: in-memory work only, bounded by the catalog size; the settings, tenant and detector ports must answer
from memory. Writes happen after the response. Sync: timeout, size, prefix and depth caps above; purge deletes in
chunks.

The challenge and appeal counters add one cache item per client network. Use a dedicated pool that drops expired
items (Redis, or APCu on a single node) for `challenge.rate_limit.cache_pool` and `appeals.rate_limit.cache_pool`,
not a filesystem `cache.app` (expired items stay until a prune); see
[CONFIGURATION.md](CONFIGURATION.md#rate-limit-counters). The proof-of-work bundle's challenge endpoint
(`/_nowo/altcha/challenge`, exempt from classification) is not rate-limited by this bundle: generating a challenge is
a cheap HMAC with no storage, and a per-network counter there would add a cache write per request. Rely on that
bundle's guidance, or limit the path at the reverse proxy or with the framework's rate limiter.

The allowlist snapshot is written with mode 0640 whatever the umask (the content is HMACs, operator ids, CIDRs and
expiries, not secret); the web server and the compile command's user share its group. Workers read it again at
least every 60 seconds whatever its stamp, as they do for the ranges file, so a new file that reuses an old one's
inode, mtime second and size cannot keep a revoked entry in force.

## CSRF and admin UI

The filter forms are GET forms without CSRF (they change nothing); the cursors are validated by shape and only order
rows (a tampered one is the first page). Every change form is a POST form with a CSRF token; an invalid token
answers 422 and changes nothing. The token id is per form while the host keeps per-form token ids; with the stateless
CSRF of the Symfony 7.2+ recipe (`framework.form.csrf_protection.token_id: submit`) the check is same-origin
instead (`Sec-Fetch-Site`, `Origin` or `Referer`, else a double-submitted token), which still refuses cross-site
posts. Behind a reverse proxy configure the trusted proxy headers, or the origin check cannot know the site's origin. The build requires CSRF protection when `ui.enabled` is on. The dialogs load
the same server-rendered forms; no change is possible through a GET.

## Dependency and updates

`composer audit` runs in CI. The catalog data is a separate, versioned package: review its changelog before updating;
the sync never downloads catalog data, only the range feeds the installed catalog names.

## Residual risks

- Crawlers using residential proxies and browser User-Agents are not identified (evidence only).
- A proof of work costs a real browser a second or two; a crawler that runs a browser, or a solver farm, can pay it.
  Everyone behind the same /24 or /48 with the same User-Agent can share a pass until it expires.
- On several nodes the proof-of-work replay cache must be shared (and locked), or a solution can be used once per
  node.
- A vendor that publishes wrong ranges verifies wrong addresses; the gate limits only implausible changes.
- Until the first sync (or after `max_age_days`) spoofs are only `declared_bot`.
- Reverse-DNS verification can be slowed down, never bypassed: an attacker with many /24 or /64 networks can still
  push genuine candidates out of `max_candidates` before a run takes them, and PTR names under a slow zone it controls
  use `lookup_timeout` each, so a run checks fewer candidates. A genuine claim then stays `declared_bot`, as in 0.2.0,
  and is checked after a later request. Run `rdns:verify` often, and raise `max_candidates` if the table fills.
- Reverse DNS proves only what the operator's DNS says. A claim of an entry checked by reverse DNS from an unverified
  address stays `declared_bot`; block such claims by purpose if the zone needs it.
- With `catalog.store: file` the ranges file is per node; a node whose sync fails serves older ranges until they go
  stale. With `catalog.store: cache` (0.3) every pod reads one signed copy from the shared pool: whoever can write the
  pool with the signing key decides the verified ranges of every pod, so the pool needs a dedicated database or ACL
  user, and `cache_secret` is a secret like `kernel.secret`. A flushed or evicted pool leaves each pod on its last good
  copy until a full sync republishes it.
- Ranges older than `max_age_days` still verify the addresses they list; they only stop proving spoofs.
- Allow entries reach the other nodes at their next compile (every minute when scheduled); a revoked entry keeps
  working there until then.
- An appeal link can be shared: anyone holding it can send an appeal for that reference from their own network
  (merged into the open one, and the allow entry of an approval is for the network of the first submission).
- A tenant erasure removes allow entries from the database; the snapshots drop them at the next compile.
- A zone mode or setting change compares the value the form showed with the current one, then writes: two admins
  saving within the same instant can both pass the check (the last write wins, both are audited).

## Release security checklist (12.4.1)

Confirm before each 0.x tag and 1.0.0 in the release PR or tag note:

| # | Item | How |
| --- | --- | --- |
| 1 | SECURITY.md current | This file and [`.github/SECURITY.md`](../.github/SECURITY.md) (supported versions) |
| 2 | `.env` ignored | `.gitignore` covers `.env`; demos ship `.env.example` with placeholders only |
| 3 | No secrets in the repository | No credential in code, tests, fixtures, demos or docs (GitGuardian / `gitleaks`) |
| 4 | Safe configuration and recipe | Recipe and defaults: observe only, no zone enforced, search engines allowlisted, outbound guarded |
| 5 | Input / output | Feed parser and gate caps, exact identifiers, static messages; 403 never echoes input |
| 6 | Dependencies | `composer audit` clean (CI and before the tag) |
| 7 | No secrets in logs | Static messages, no address / User-Agent / secret in logs or events |
| 8 | Cryptography | HMAC-SHA256 keyed by an env secret, monthly key; SHA-256 for hashes only |
| 9 | Permissions and exposure | Without `ui.enabled`, challenge zones or appeals: no route. Public: the verify endpoint and the appeal pages (rate-limited, signed links and tokens, proof of work); admin pages behind `AiGuardGuard`; spoofed verdicts never allowlisted (tests) |
| 10 | Limits / DoS | Feed caps, fail-open and worker tests green |
| 11 | AI security audit (REQ-SEC-004) | Immediate audit of the slice recorded with a passing grade, every blocking finding fixed |

## Reporting

Report vulnerabilities privately through GitHub Security Advisories of `nowo-tech/AiGuardBundle` or as described in
[`.github/SECURITY.md`](../.github/SECURITY.md). Please do not open a public issue.
