# Architecture

## Table of contents

- [Layers](#layers)
- [Request flow](#request-flow)
- [Catalog flow](#catalog-flow)
- [Storage](#storage)
- [Extension points](#extension-points)
- [Planned slots](#planned-slots)

## Layers

Deptrac enforces the layers (`deptrac.yaml`, REQ-ARCH-001/002):

| Layer | Namespace | May use |
| --- | --- | --- |
| Domain | `Domain\*` (Model, Catalog, Policy, Decision, Event, Port, Exception) | PSR clock/log/event contracts only |
| Application | `Application\*` (RequestClassifier, PolicyEvaluator, GuardRequest, DecisionRecordFactory, Purger, Catalog\*, Admin\OverviewReport) | Domain |
| Infrastructure | `Infrastructure\{Catalog,Http,Dbal,Doctrine,Support}` | Domain, Application, Doctrine, the catalog package, OutboundUrlGuard |
| UI | `Infrastructure\Symfony\{Http,Command,Attribute,Controller,Form,Security,Routing,Event,View}` | the above, Symfony HttpKernel / Console / Form / Security / Twig, UiKit, FormKit |
| Composition | `Infrastructure\Symfony\DependencyInjection`, `NowoAiGuardBundle` | everything |
| Bridge | `Bridge\Messenger` | Domain, Messenger |

The domain holds no Symfony, Doctrine or HTTP type: a DDD host implements the ports with its own adapters, a standard
host uses the shipped ones.

## Request flow

```
kernel.request (16) ─ AiGuardListener::onRequest
   RequestFactsFactory   (method, scheme, host, path, client IP via trusted proxies, UA, allowlisted headers, route,
                          controller, authenticated, correlation id)
   GuardRequest::guard   settings (port) → exempt? → zone (PolicySet) → mode → tenant (ports)
                         → RequestClassifier (snapshot in memory, detectors) → PolicyEvaluator → events
                         → DecisionRecordFactory (hashes, excerpt, store flag)
   blocked? → BlockedResponseFactory (403 HTML / problem+json)
   request attributes: verdict, decision, pending record
kernel.terminate ─ AiGuardListener::onTerminate → DecisionSinkInterface (DBAL store or Messenger) → attribute removed
```

No database query, network call or lock on this path. The only shared state is the compiled snapshot, replaced as a
whole when the ranges file stamp changes.

## Catalog flow

```
nowo:ai-guard:catalog:sync / import
   CatalogSync → RangesFetcherInterface (GuardedRangesFetcher over OutboundUrlGuard, or disabled)
              → RangesParser → PlausibilityGate → RangesStoreInterface (JsonFileRangesStore: temp file + rename;
                                                                     0.3 CacheRangesStore: shared PSR-6 pool, data then marker)
              → CatalogStateStoreInterface (sync history) → AiCatalogUpdated / AiCatalogSyncFailed
workers: CompiledSnapshotProvider re-checks the stamp (file stat or generation marker) every refresh_seconds and recompiles on change
```

## Storage

`DbalDecisionStore` inserts the row (idempotent by id) and upserts the daily aggregate (`hits = hits + 1`) in one
write unit (`transaction-doctrine`, replayed on deadlock / lock wait / serialization failure, CONFLICT_001 after the
last attempt). `DbalCatalogStateStore` keeps the sync history. The Doctrine entities exist for schema tooling only
(read-only, XML or attribute mapping, prefix and collations applied by `SchemaMetadataListener`); the bundle never
uses the entity manager's unit of work, so it never flushes, clears or resets a host manager.

0.2 adds `DbalAllowEntriesStore` (allow entries, versioned revoke, `active_key` unique index) and the per-node
snapshot: `AllowSnapshotWriter` compiles the entries in force into `AllowSnapshotFile` (atomic rename under a lock),
`CompiledAllowSnapshotProvider` serves it to the request path. Policy changes go through `AllowlistManager` and
`SettingsManager` (Application\Policy), which check, write, compile and hand the change to `PolicyAuditor` (event and
audit sink). Runtime settings are read and written through `nowo-tech/runtime-setting-contract`
(`Bridge\RuntimeSetting`); the audit bundle's action log is reached through `Bridge\AuditKit`.

## Extension points

Ports (`Domain\Port`): `AiGuardConfigProviderInterface`, `TenantResolverInterface`, `TenantPolicyProviderInterface`,
`DetectorInterface`, `DecisionSinkInterface`, `DecisionStoreInterface`, `CatalogStateStoreInterface`,
`RangesStoreInterface`, `RangesFetcherInterface`, `CatalogDataInterface`, `CatalogSnapshotProviderInterface`,
`IdGeneratorInterface`, `WriteRunnerInterface`, and for the admin pages `DecisionReaderInterface`,
`DecisionReferenceBackfillInterface`, `AiGuardAccessCheckerInterface`, `ActorResolverInterface`,
`AllowEntriesStoreInterface`, `AllowSnapshotProviderInterface`, `AllowSnapshotWriterInterface`,
`AiGuardSettingsWriterInterface`, `AiGuardAuditSinkInterface`. Events in
`Domain\Event`; the access event `nowo_ai_guard.access_check` in `Infrastructure\Symfony\Event`.

## Planned slots

The 0.1 model already carries what later releases need: `Stage` on verdicts (edge now, a later text stage),
`Action::Challenge|Throttle|Flag` (refused by configuration until they ship), `VerdictClass::VerifiedAgent` (signed
agents), the decision reference shown on the 403 page (appeals), the tenant reference on every record (admin UI per
organisation). See [ROADMAP.md](ROADMAP.md).
