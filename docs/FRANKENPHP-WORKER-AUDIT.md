# FrankenPHP worker audit (`resetKernel = false`)

## Table of contents

- [Scope](#scope)
- [Findings](#findings)
- [The only cache](#the-only-cache)
- [Worker test](#worker-test)
- [Static analysis](#static-analysis)
- [Host rules](#host-rules)

Audited revision: 0.1.0 (pre-release, `[Unreleased]`).

## Scope

FrankenPHP worker mode with the kernel booted once, kept alive and **not reset** between requests (the
`services_resetter` is not relied on). Every bundle service must give the same answer to the next request, the next
client and the next tenant.

## Findings

| Area | State per request | Verdict |
| --- | --- | --- |
| Listener | verdict, decision and pending record stored on the `Request` attributes; the pending record is removed on `kernel.terminate` | ✅ |
| Decision sink | written or dispatched on the request's own `kernel.terminate`; nothing buffered in the service | ✅ |
| Classifier, evaluator, record factory | stateless; the clock is read per call | ✅ |
| Policy | built once at container compile (immutable `PolicySet`) | ✅ |
| Settings and tenants | read through the ports on every request; the shipped adapters are immutable | ✅ |
| Catalog data | parsed once per process (immutable data from the installed package) | ✅ |
| Snapshot provider | process cache of the compiled snapshot, see below | ✅ |
| `X-Forwarded-For` warning | one boolean "already warned" per process (log noise only) | ✅ |
| Stores | DBAL connection of the host; one write unit per decision; no entity manager state | ✅ |
| Detectors (host) | must be stateless (documented) | host |

## The only cache

`CompiledSnapshotProvider` keeps the last compiled `CatalogSnapshot`, the stamp (inode, mtime, size) of the ranges
file and the time it was checked. It holds no request data. It re-checks the stamp at most every
`catalog.refresh_seconds` and replaces the snapshot as a whole when the file changed, so a sync on the node reaches
every worker within seconds without a restart. An unreadable file keeps the previous snapshot and logs an error.

With `catalog.store: cache` (0.3) the stamp is the shared generation marker, read at most every
`catalog.refresh_seconds`; the memoised snapshot is replaced only through that check, never by a kernel reset (none is
needed). `CacheRangesStore` holds the pool, its key and one flag (whether this instance has read or written a
generation, a fact about the shared store, never request data); the reader instance uses it to keep the last good copy
when the pool answers a miss. `SharedRangesTest` keeps two kernels alive without the services resetter.

`CompiledAllowSnapshotProvider` (0.2) does the same for the allowlist snapshot file: last snapshot, stamp and check
time, no request data. `AllowlistManager`, `SettingsManager`, `PolicyAuditor`, the audit sinks and the controllers keep
nothing between calls; the runtime settings contract memoises per request and checks its version token.

## Worker test

`tests/Integration/Worker/WorkerModeTest.php`: one kernel (debug off) serves 5 000 requests rotating two tenants with
different overrides (one allows everything, one lowers the zone to observe) and no tenant, spoofed, verified and
human clients. Halfway the ranges file is replaced and the clock advanced: the next requests see the new ranges
(old verified addresses become spoofs). Every response matches its own request, nothing is pending on a request
after `kernel.terminate`, the aggregate total equals the request count, and memory growth after the warm-up stays
below 2 MiB. `tests/Integration/Messenger/MessengerTest.php` checks one message per request with an async transport.
`WorkerModeTest::allowEntriesReachEveryWorkerWithoutStaleState` serves 1 200 requests on one kernel while entries are
created and revoked and another node replaces the snapshot file: after each change and the refresh interval every
request sees the current list, never a stale one.
`WorkerModeTest::passesNeverLeakBetweenVisitorsOfOneWorker` serves 1 500 requests on one kernel to two visitors of a
challenge zone (different networks and browsers): the pass one visitor earns halfway lets only that visitor through,
the other's copied cookie is challenged, and the codec, gate and issuer keep no per-request state.
The appeal services (`AppealKeys`, `AppealSubmitter`, `AppealReviewer`, `AppealLinker`, `AppealRateLimiter`, the
DBAL appeal store and the personal data port) hold only configuration: the link and form tokens are stateless HMACs,
the counters live in the rate limiter cache and the reference, network and message pass as arguments.
`AppealOperationsTest::oneBootedKernelTakesAppealsOfTwoNetworksWithNothingKept` serves 600 status requests from two
networks on one kernel while the appeal is rejected halfway: each sees only its own network's appeal and the current
status, and memory growth after the warm-up stays below 2 MiB.

## Static analysis

PHPStan level max with `nowo-tech/phpstan-frankenphp` (classic, worker-strict and hardening rulesets) and Igor
(`composer igor`). Accepted Igor findings are annotated in place with `@igor-ignore` and a reason (0.2 adds the allowlist snapshot
cache, the runtime settings updater call and `DateTimeImmutable::add()`); in 0.1 they were the
snapshot cache (two lines) and a false positive on `DateTimeImmutable::setTimezone()`; the write-unit closures are
called at once and not kept.

## Host rules

- Ports (`config_provider`, `tenant_resolver`, `tenant_policy_provider`) and detectors must be stateless or cache
  with a version check; they must not keep request data in properties.
- Run `nowo:ai-guard:catalog:sync` on every node (or share the ranges file): workers follow the file.
