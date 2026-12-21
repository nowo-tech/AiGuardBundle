# Detection and the catalog

## Table of contents

- [The catalog](#the-catalog)
- [Verdict steps](#verdict-steps)
- [Evidence codes](#evidence-codes)
- [Range feeds](#range-feeds)
- [What the bundle cannot know](#what-the-bundle-cannot-know)

## The catalog

`nowo-tech/ai-crawler-catalog` is a data package: operators (id, name, group `ai` / `search_engine` / `archive`),
and entries (User-Agent tokens, robots.txt tokens, purpose, whether the operator says it honours robots.txt, and the
verification methods: published range feeds, reverse-DNS suffixes, signature agents). Entries the maintainers could
not confirm are marked as such in the data. The bundle loads the data once per process (`PackageCatalogData`),
validates it, and compiles it with the accepted ranges into a `CatalogSnapshot`: one case-insensitive token regex and
sorted, merged address intervals searched by binary search.

The snapshot version is `<catalog data version>+<12 hex of the accepted ranges>` and is stored on every decision.

## Verdict steps

| Step | Condition | Verdict | Evidence |
| --- | --- | --- | --- |
| 1 | Tokens of exactly one operator in the User-Agent, address inside one of its entries' ranges | `verified_bot` | `UA_TOKEN:<entry>`, `IP_RANGE:<entry>` |
| 1b | Same operator, the entry publishes no ranges, `rdns.enabled`, address verified by reverse DNS within `rdns.positive_ttl` (0.2.1) | `verified_bot` | `UA_TOKEN:<entry>`, `RDNS_VERIFIED:<entry>` |
| 2 | Same operator, the entry publishes no ranges or none were accepted yet | `declared_bot` | `UA_TOKEN:<entry>` (and `RDNS_PENDING` when the entry is checked by reverse DNS) |
| 3 | Same, client address unknown | `declared_bot` | `IP_UNKNOWN` |
| 4 | Same, ranges older than `catalog.max_age_days` | `declared_bot` | `RANGES_STALE:<entry>` |
| 5 | Same, fresh ranges, address outside | `spoofed_bot` | `IP_OUTSIDE_PUBLISHED:<entry>` |
| 6 | Tokens of two or more operators | scored | `UA_CONFLICT` |
| 7 | No token, address inside the ranges of an agent entry (user-triggered fetchers) | `attributed_agent` (medium) | `IP_RANGE:<entry>` |
| 8 | Otherwise | `suspected_automation` (medium / high band) or `unknown` (low) | detector codes |

Step 8 sums the weights of the evidence signals (strongest per group, each clamped to -3..3) on top of the zone's
prior: `score = sigmoid(logit(prior) + Σ)`. With the defaults (prior 0.05, medium 0.5, high 0.85) one strong
signal (weight 3) reaches medium; high needs two independent groups.

A User-Agent token match is a claim; only steps 1, 1b and 5 use the address. Step 1b reads the addresses the sync
verified (see [Reverse DNS](CONFIGURATION.md#reverse-dns)); it never looks up DNS on the request. Search-engine crawlers are allowlisted by
default but still verified, so a fake search-engine User-Agent from elsewhere is `spoofed_bot` and is never covered by
the allowlist.

## Evidence codes

| Code | Source |
| --- | --- |
| `UA_TOKEN:<entry>` | catalog token found |
| `IP_RANGE:<entry>` | address inside the entry's ranges |
| `IP_OUTSIDE_PUBLISHED:<entry>` | address outside fresh ranges |
| `IP_UNKNOWN` | no client address |
| `RANGES_STALE:<entry>` | ranges too old to prove a spoof |
| `RDNS_VERIFIED:<entry>` | address verified by forward-confirmed reverse DNS (0.2.1) |
| `RDNS_PENDING` | claim of an entry checked by reverse DNS, address not verified yet (0.2.1) |
| `UA_CONFLICT` | tokens of two operators |
| `ERROR` | classification failed (fail-open or fail-closed decision) |
| your codes | your detectors |

## Range feeds

`nowo:ai-guard:catalog:sync` downloads every `verification.ranges` URL of the catalog through OutboundUrlGuard:
https only, host allowlist (the catalog's own hosts by default), DNS pinning, no redirects, 10 s timeout, 1 MiB cap.
By default one format is read: `prefixes_json` (an object with a `prefixes` list of `ipv4Prefix` / `ipv6Prefix`).
`catalog.formats` adds `sail_toml` and `cidr_text` (0.2.1, see [Range formats](CONFIGURATION.md#range-formats));
sources in other formats are skipped with `FORMAT_NOT_SUPPORTED`. A feed is accepted only when it
parses (at most 50 000 prefixes), is not empty, has no network broader than /8 or /16, and its prefix count changed by
less than `max_change_ratio`. A refused or failed feed keeps the previous accepted ranges; the source shows as
`degraded` in `catalog:status` and an `AiCatalogSyncFailed` event is dispatched.

## What the bundle cannot know

- A crawler that hides its identity and uses residential addresses looks like a browser; detectors can raise
  evidence but evidence alone never blocks.
- When a User-Agent names several catalog entries, the first one with fresh ranges is judged, so adding a token
  without ranges cannot hide a spoof.
- Operators that publish no ranges can only be `declared_bot`; reverse-DNS verification is planned (0.2) but never runs
  on the request path.
- Robots.txt is a separate control: the catalog's `robots_tokens` let you write it; the bundle enforces at the HTTP
  layer whether or not a crawler honours it.
