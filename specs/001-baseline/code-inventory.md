# Code inventory — 100% traceability

**Baseline spec**: [`spec.md`](spec.md)  
**Package**: `nowo-tech/ai-guard-bundle`  
**Last audited**: 2026-12-17 (0.1.0, branch `feat/ai-guard-0.1.0`)

Scope: every file under `src/` (PHP classes, interfaces and enums, the Doctrine XML mappings, the Twig template, the
translation catalogues). Audit command: `find src -type f | wc -l` → **120**. Requirement IDs are defined in
[`spec.md`](spec.md#functional-requirements).

| Source file | Spec section | Requirement IDs |
| --- | --- | --- |
| `src/Application/Catalog/CatalogStatus.php` | Catalog | FR-CATALOG-002 |
| `src/Application/Catalog/CatalogSync.php` | Catalog | FR-CATALOG-002 |
| `src/Application/Catalog/PlausibilityGate.php` | Catalog | FR-CATALOG-002 |
| `src/Application/Catalog/RangesParser.php` | Catalog | FR-CATALOG-002 |
| `src/Application/Catalog/SourceStatus.php` | Catalog | FR-CATALOG-002 |
| `src/Application/Catalog/SyncReport.php` | Catalog | FR-CATALOG-002 |
| `src/Application/DecisionRecordFactory.php` | Decisions and storage | FR-DECISION-001 |
| `src/Application/GuardOutcome.php` | Edge | FR-EDGE-001 |
| `src/Application/GuardRequest.php` | Edge | FR-EDGE-001, FR-POLICY-001 |
| `src/Application/PolicyEvaluator.php` | Policy | FR-POLICY-002 |
| `src/Application/Purger.php` | Decisions and storage | FR-STORAGE-001 |
| `src/Application/RequestClassifier.php` | Classification | FR-CLASSIFY-001, FR-CLASSIFY-002 |
| `src/Application/Sampler.php` | Decisions and storage | FR-DECISION-001 |
| `src/Bridge/Messenger/MessengerDecisionSink.php` | Decisions and storage | FR-DECISION-002 |
| `src/Bridge/Messenger/RecordAiGuardDecision.php` | Decisions and storage | FR-DECISION-002 |
| `src/Bridge/Messenger/RecordAiGuardDecisionHandler.php` | Decisions and storage | FR-DECISION-002 |
| `src/Domain/Catalog/CatalogEntry.php` | Catalog | FR-CATALOG-001 |
| `src/Domain/Catalog/CatalogSnapshot.php` | Catalog | FR-CATALOG-001 |
| `src/Domain/Catalog/CatalogState.php` | Catalog | FR-CATALOG-001 |
| `src/Domain/Catalog/Cidr.php` | Catalog | FR-CATALOG-001 |
| `src/Domain/Catalog/IpRangeSet.php` | Catalog | FR-CATALOG-001 |
| `src/Domain/Catalog/RangeSource.php` | Catalog | FR-CATALOG-001 |
| `src/Domain/Catalog/SourceRanges.php` | Catalog | FR-CATALOG-001 |
| `src/Domain/Decision/DecisionRecord.php` | Decisions and storage | FR-DECISION-001 |
| `src/Domain/Event/AiCatalogSyncFailed.php` | Events and console | FR-EVENT-001 |
| `src/Domain/Event/AiCatalogUpdated.php` | Events and console | FR-EVENT-001 |
| `src/Domain/Event/AiPolicyEnforced.php` | Events and console | FR-EVENT-001 |
| `src/Domain/Event/AiTrafficClassified.php` | Events and console | FR-EVENT-001 |
| `src/Domain/Exception/AiGuardException.php` | Model | FR-MODEL-001 |
| `src/Domain/Exception/CatalogException.php` | Model | FR-MODEL-001 |
| `src/Domain/Exception/InvalidValueException.php` | Model | FR-MODEL-001 |
| `src/Domain/Model/Action.php` | Model | FR-MODEL-001 |
| `src/Domain/Model/AiGuardSettings.php` | Model | FR-MODEL-002 |
| `src/Domain/Model/Band.php` | Model | FR-MODEL-001 |
| `src/Domain/Model/Confidence.php` | Model | FR-MODEL-001 |
| `src/Domain/Model/Decision.php` | Model | FR-MODEL-001 |
| `src/Domain/Model/DecisionId.php` | Model | FR-MODEL-001 |
| `src/Domain/Model/Mode.php` | Model | FR-MODEL-001 |
| `src/Domain/Model/Purpose.php` | Model | FR-MODEL-001 |
| `src/Domain/Model/ReasonCode.php` | Model | FR-MODEL-001 |
| `src/Domain/Model/RequestFacts.php` | Model | FR-MODEL-001 |
| `src/Domain/Model/Signal.php` | Model | FR-MODEL-001 |
| `src/Domain/Model/SignalKind.php` | Model | FR-MODEL-001 |
| `src/Domain/Model/Stage.php` | Model | FR-MODEL-001 |
| `src/Domain/Model/TenantRef.php` | Model | FR-MODEL-001 |
| `src/Domain/Model/Verdict.php` | Model | FR-MODEL-001 |
| `src/Domain/Model/VerdictClass.php` | Model | FR-MODEL-001 |
| `src/Domain/Model/ZoneId.php` | Model | FR-MODEL-001 |
| `src/Domain/Policy/Allowlist.php` | Policy | FR-POLICY-001, FR-POLICY-002 |
| `src/Domain/Policy/PolicySet.php` | Policy | FR-POLICY-001, FR-POLICY-002 |
| `src/Domain/Policy/Rule.php` | Policy | FR-POLICY-001, FR-POLICY-002 |
| `src/Domain/Policy/RuleCondition.php` | Policy | FR-POLICY-001, FR-POLICY-002 |
| `src/Domain/Policy/Scoring.php` | Policy | FR-POLICY-001, FR-POLICY-002 |
| `src/Domain/Policy/TenantPolicyOverride.php` | Policy | FR-POLICY-001, FR-POLICY-002 |
| `src/Domain/Policy/Zone.php` | Policy | FR-POLICY-001, FR-POLICY-002 |
| `src/Domain/Policy/ZoneMatcher.php` | Policy | FR-POLICY-001, FR-POLICY-002 |
| `src/Domain/Port/AiGuardConfigProviderInterface.php` | Model | FR-MODEL-001 |
| `src/Domain/Port/CatalogDataInterface.php` | Model | FR-MODEL-001 |
| `src/Domain/Port/CatalogSnapshotProviderInterface.php` | Model | FR-MODEL-001 |
| `src/Domain/Port/CatalogStateStoreInterface.php` | Model | FR-MODEL-001 |
| `src/Domain/Port/DecisionSinkInterface.php` | Model | FR-MODEL-001 |
| `src/Domain/Port/DecisionStoreInterface.php` | Model | FR-MODEL-001 |
| `src/Domain/Port/DetectorInterface.php` | Model | FR-MODEL-001 |
| `src/Domain/Port/IdGeneratorInterface.php` | Model | FR-MODEL-001 |
| `src/Domain/Port/RangesFetcherInterface.php` | Model | FR-MODEL-001 |
| `src/Domain/Port/RangesStoreInterface.php` | Model | FR-MODEL-001 |
| `src/Domain/Port/TenantPolicyProviderInterface.php` | Model | FR-MODEL-001 |
| `src/Domain/Port/TenantResolverInterface.php` | Model | FR-MODEL-001 |
| `src/Domain/Port/WriteRunnerInterface.php` | Model | FR-MODEL-001 |
| `src/Infrastructure/Catalog/CompiledSnapshotProvider.php` | Catalog | FR-CATALOG-003 |
| `src/Infrastructure/Catalog/JsonFileRangesStore.php` | Catalog | FR-CATALOG-003 |
| `src/Infrastructure/Catalog/PackageCatalogData.php` | Catalog | FR-CATALOG-001 |
| `src/Infrastructure/Dbal/ConnectionOnlyRegistry.php` | Decisions and storage | FR-CONCURRENCY-001 |
| `src/Infrastructure/Dbal/DbalCatalogStateStore.php` | Decisions and storage | FR-STORAGE-001 |
| `src/Infrastructure/Dbal/DbalDecisionStore.php` | Decisions and storage | FR-STORAGE-001 |
| `src/Infrastructure/Dbal/DbalWriteRunner.php` | Decisions and storage | FR-CONCURRENCY-001 |
| `src/Infrastructure/Dbal/TableNames.php` | Decisions and storage | FR-STORAGE-001 |
| `src/Infrastructure/Doctrine/Entity/AiGuardCatalogState.php` | Decisions and storage | FR-STORAGE-001 |
| `src/Infrastructure/Doctrine/Entity/AiGuardDailyStat.php` | Decisions and storage | FR-STORAGE-001 |
| `src/Infrastructure/Doctrine/Entity/AiGuardDecision.php` | Decisions and storage | FR-STORAGE-001 |
| `src/Infrastructure/Doctrine/SchemaMetadataListener.php` | Decisions and storage | FR-STORAGE-001 |
| `src/Infrastructure/Http/GuardedRangesFetcher.php` | Catalog | FR-CATALOG-002 |
| `src/Infrastructure/Support/DisabledRangesFetcher.php` | Catalog | FR-CATALOG-002 |
| `src/Infrastructure/Support/InstanceTenantPolicy.php` | Policy | FR-POLICY-002 |
| `src/Infrastructure/Support/NullCatalogStateStore.php` | Decisions and storage | FR-DECISION-002 |
| `src/Infrastructure/Support/NullDecisionSink.php` | Decisions and storage | FR-DECISION-002 |
| `src/Infrastructure/Support/NullDecisionStore.php` | Decisions and storage | FR-DECISION-002 |
| `src/Infrastructure/Support/StaticConfigProvider.php` | Model | FR-MODEL-002 |
| `src/Infrastructure/Support/StoreDecisionSink.php` | Decisions and storage | FR-DECISION-002 |
| `src/Infrastructure/Support/UuidIdGenerator.php` | Decisions and storage | FR-DECISION-001 |
| `src/Infrastructure/Symfony/Attribute/AiGuardZone.php` | Policy | FR-POLICY-001, FR-CLASSIFY-002 |
| `src/Infrastructure/Symfony/Attribute/AsAiGuardDetector.php` | Policy | FR-POLICY-001, FR-CLASSIFY-002 |
| `src/Infrastructure/Symfony/Command/CatalogImportCommand.php` | Events and console | FR-CONSOLE-001 |
| `src/Infrastructure/Symfony/Command/CatalogStatusCommand.php` | Events and console | FR-CONSOLE-001 |
| `src/Infrastructure/Symfony/Command/CatalogSyncCommand.php` | Events and console | FR-CONSOLE-001 |
| `src/Infrastructure/Symfony/Command/ClassifyCommand.php` | Events and console | FR-CONSOLE-001 |
| `src/Infrastructure/Symfony/Command/CommandExit.php` | Events and console | FR-CONSOLE-001 |
| `src/Infrastructure/Symfony/Command/PurgeCommand.php` | Events and console | FR-CONSOLE-001 |
| `src/Infrastructure/Symfony/DependencyInjection/Compiler/AiGuardZonePass.php` | Bundle and DI | FR-BUNDLE-001, FR-BUNDLE-002 |
| `src/Infrastructure/Symfony/DependencyInjection/ConfigurationTree.php` | Bundle and DI | FR-BUNDLE-001, FR-BUNDLE-002 |
| `src/Infrastructure/Symfony/DependencyInjection/PolicyFactory.php` | Bundle and DI | FR-BUNDLE-001, FR-BUNDLE-002 |
| `src/Infrastructure/Symfony/DependencyInjection/ServiceDefinitions.php` | Bundle and DI | FR-BUNDLE-001, FR-BUNDLE-002 |
| `src/Infrastructure/Symfony/Http/AiGuardListener.php` | Edge | FR-EDGE-001 |
| `src/Infrastructure/Symfony/Http/BlockedResponseFactory.php` | Edge | FR-EDGE-002 |
| `src/Infrastructure/Symfony/Http/RequestFactsFactory.php` | Edge | FR-EDGE-003 |
| `src/NowoAiGuardBundle.php` | Bundle and DI | FR-BUNDLE-001 |
| `src/Resources/config/doctrine/AiGuardCatalogState.orm.xml` | Decisions and storage | FR-STORAGE-001 |
| `src/Resources/config/doctrine/AiGuardDailyStat.orm.xml` | Decisions and storage | FR-STORAGE-001 |
| `src/Resources/config/doctrine/AiGuardDecision.orm.xml` | Decisions and storage | FR-STORAGE-001 |
| `src/Resources/translations/NowoAiGuardBundle.ca.yaml` | Translations | FR-I18N-001 |
| `src/Resources/translations/NowoAiGuardBundle.de.yaml` | Translations | FR-I18N-001 |
| `src/Resources/translations/NowoAiGuardBundle.en.yaml` | Translations | FR-I18N-001 |
| `src/Resources/translations/NowoAiGuardBundle.es.yaml` | Translations | FR-I18N-001 |
| `src/Resources/translations/NowoAiGuardBundle.eu.yaml` | Translations | FR-I18N-001 |
| `src/Resources/translations/NowoAiGuardBundle.fr.yaml` | Translations | FR-I18N-001 |
| `src/Resources/translations/NowoAiGuardBundle.gl.yaml` | Translations | FR-I18N-001 |
| `src/Resources/translations/NowoAiGuardBundle.it.yaml` | Translations | FR-I18N-001 |
| `src/Resources/translations/NowoAiGuardBundle.nl.yaml` | Translations | FR-I18N-001 |
| `src/Resources/translations/NowoAiGuardBundle.pt.yaml` | Translations | FR-I18N-001 |
| `src/Resources/views/blocked.html.twig` | Edge | FR-EDGE-002 |
