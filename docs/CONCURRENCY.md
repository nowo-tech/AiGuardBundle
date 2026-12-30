# Concurrency

## Table of contents

- [Request path](#request-path)
- [Decision writes (REQ-RUNTIME-003)](#decision-writes-req-runtime-003)
- [Allow entries](#allow-entries)
- [Zone modes and settings](#zone-modes-and-settings)
- [Messenger redelivery](#messenger-redelivery)
- [Catalog sync](#catalog-sync)
- [Exit codes](#exit-codes)
- [Tests](#tests)

## Request path

Classification takes no lock and reads no shared mutable data except the compiled catalog snapshot, which a worker
replaces as a whole (one assignment) when the ranges file changes. Two requests never share a decision: the
decision, verdict and pending record live in their own request's attributes.

## Decision writes (REQ-RUNTIME-003)

Each decision is one write unit on the bundle's connection (`transaction-doctrine` `WriteUnit` +
`DoctrineTransactionRunner`):

1. Insert the decision row when it is stored: `INSERT … ON DUPLICATE KEY UPDATE id = id` (MySQL / MariaDB) or
   `ON CONFLICT (id) DO NOTHING` (PostgreSQL, SQLite). A replayed unit never creates a second row.
2. Upsert the daily aggregate with a single atomic statement: `hits = hits + 1` on the composite key (day, zone,
   tenant, class, operator, purpose, action, would-be action). Concurrent writers never lose a count and never read
   then write.

When the row already existed (a redelivery), the aggregate is not incremented again. A deadlock, lock-wait timeout or
serialization failure replays the unit (`write_unit.max_attempts`, default 3); after the last attempt the write gives
up with `ConcurrencyConflict` (CONFLICT_001). On the HTTP path that only logs an error: the response is already sent
and the request is never affected. The admin change routes (0.2) answer a stale revoke or value as a form error, not
as a 409.

## Allow entries

- Create: one write unit inserts the entry with `active_key` = SHA-256 of kind, value, zone and tenant; the unique
  index refuses a second entry in force, also from a concurrent writer on another node (`duplicate`). An expired
  entry gives its key up in the same unit; revoke clears it.
- Revoke: `UPDATE … SET revoked_at, version = version + 1 WHERE id = ? AND version = ? AND revoked_at IS NULL`; zero
  rows means the entry changed meanwhile (`stale`, the page shows it again).
- Snapshot: the compile takes an exclusive `flock` on a sidecar lock file, reads the entries in force, and writes
  the file to a temporary name and renames it; an unchanged list is not rewritten. Concurrent compiles on a node run
  one after the other and the file is always complete. Workers compare the file stamp (inode, mtime, size) every
  `catalog.refresh_seconds` and replace their snapshot as a whole.

`tests/Integration/Database/DbalStoresTest.php` runs four processes creating the same entry and compiling at once:
exactly one entry is in force and every read of the file during the run is a complete snapshot.

## Zone modes and settings

The form carries the value it showed; the save compares it with the current one (fingerprinted) and refuses a change
made meanwhile. The write goes through the runtime settings contract's updater.

## Messenger redelivery

A redelivered `RecordAiGuardDecision` of a stored decision changes nothing. A redelivered message of a decision that
was not stored as a row (a plain allow) has no id to deduplicate against, so its aggregate can count one extra hit.
Aggregates are traffic statistics; this bounded over-count is accepted.

## Catalog sync

The ranges file is written to a temporary file and renamed, so a worker reads the previous or the new file, never a
partial one; the stamp includes the inode. Two syncs running at once each write a complete file; the last rename
wins and both record their history. Schedule one sync per node.

With `catalog.store: cache` (0.3) the same holds across pods: the data item (generation and whole document) is one
PSR-6 `save()`, written before the generation marker, so a pod reads the previous value or the new one; two refreshers
at once leave the value of the last data write, complete, and a marker that names either run only makes a pod read the
data once more. Each pod compiles its own snapshot and replaces it as a whole. Schedule one refresher for all pods:
the reverse-DNS `flock` is per node, so run the sync and `rdns:verify` sequentially in one CronJob with
`concurrencyPolicy: Forbid`. A writer never publishes part of the set over a lost copy (data missing while the marker
remains is `SNAPSHOT_UNAVAILABLE`; over an empty pool only a complete full sync publishes, the partial writers refuse
with `SNAPSHOT_EMPTY`). `CacheRangesStoreTest::twoRefreshersAtOnceLeaveOneCompleteValue` interleaves two writers
between data and marker; `SharedStoreWritersTest` covers every writer after a miss; `SharedRangesTest` runs two kernels
on one pool.

## Exit codes

| Code | Meaning |
| --- | --- |
| 0 | done |
| 1 | a source failed, a store is unreadable, the catalog is degraded (`catalog:status`), or the purge skipped a retention it could not use (`RETENTION_UNUSABLE`) |
| 2 | invalid input (unknown source, unreadable file) |
| 75 | CONFLICT_001: a write unit gave up after its replays; retry later |

## Tests

`tests/Integration/Database/DbalStoresTest.php` runs four processes writing 50 decisions each on one aggregate key
(every fifth stored as a row) and checks 200 hits and 40 rows, on SQLite, MySQL 8.4, MariaDB 11.4 and PostgreSQL 17.
The Messenger test redelivers a stored decision and checks that neither the row nor the count is duplicated.
