# Concurrency

## Table of contents

- [Request path](#request-path)
- [Decision writes (REQ-RUNTIME-003)](#decision-writes-req-runtime-003)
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
and the request is never affected. There is no HTTP write endpoint in 0.1, so CONFLICT_001 is never returned as a
409.

## Messenger redelivery

A redelivered `RecordAiGuardDecision` of a stored decision changes nothing. A redelivered message of a decision that
was not stored as a row (a plain allow) has no id to deduplicate against, so its aggregate can count one extra hit.
Aggregates are traffic statistics; this bounded over-count is accepted.

## Catalog sync

The ranges file is written to a temporary file and renamed, so a worker reads the previous or the new file, never a
partial one; the stamp includes the inode. Two syncs running at once each write a complete file; the last rename
wins and both record their history. Schedule one sync per node.

## Exit codes

| Code | Meaning |
| --- | --- |
| 0 | done |
| 1 | a source failed, a store is unreadable, or the catalog is degraded (`catalog:status`) |
| 2 | invalid input (unknown source, unreadable file) |
| 75 | CONFLICT_001: a write unit gave up after its replays; retry later |

## Tests

`tests/Integration/Database/DbalStoresTest.php` runs four processes writing 50 decisions each on one aggregate key
(every fifth stored as a row) and checks 200 hits and 40 rows, on SQLite, MySQL 8.4, MariaDB 11.4 and PostgreSQL 17.
The Messenger test redelivers a stored decision and checks that neither the row nor the count is duplicated.
