# Code inventory — 100% traceability

**Baseline spec**: [`spec.md`](spec.md)  
**Package**: `nowo-tech/ai-guard-bundle`  
**Last audited**: 2026-12-30 (release 0.3.0)

Scope: every file under `src/` (PHP classes, interfaces and enums, the Doctrine XML mappings, the Twig templates, the
translation catalogues). Audit command: `git ls-files src | wc -l` → **293**. Requirement IDs are defined in
[`spec.md`](spec.md#functional-requirements).

## Table of contents

- [Bundle and DI](#bundle-and-di)
- [Model and settings](#model-and-settings)
- [Catalog](#catalog)
- [Reverse DNS](#reverse-dns)
- [Classification](#classification)
- [Policy](#policy)
- [Allow entries](#allow-entries)
- [Edge](#edge)
- [Challenge](#challenge)
- [Appeals and personal data](#appeals-and-personal-data)
- [Admin pages](#admin-pages)
- [Decisions and storage](#decisions-and-storage)
- [Events and console](#events-and-console)
- [Translations](#translations)
- [Coverage summary](#coverage-summary)

## Bundle and DI

| Source file | Requirement IDs |
| --- | --- |
| `src/Infrastructure/Symfony/DependencyInjection/AppealDefinitions.php` | FR-BUNDLE-001, FR-APPEAL-001 |
| `src/Infrastructure/Symfony/DependencyInjection/ChallengeDefinitions.php` | FR-BUNDLE-002, FR-CHALLENGE-001 |
| `src/Infrastructure/Symfony/DependencyInjection/Compiler/AiGuardZonePass.php` | FR-BUNDLE-001, FR-BUNDLE-002 |
| `src/Infrastructure/Symfony/DependencyInjection/Compiler/AuditSinkPass.php` | FR-AUDIT-001 |
| `src/Infrastructure/Symfony/DependencyInjection/Compiler/ChallengeRequirementsPass.php` | FR-BUNDLE-002, FR-CHALLENGE-001 |
| `src/Infrastructure/Symfony/DependencyInjection/Compiler/RuntimeSettingsPass.php` | FR-MODEL-002, FR-BUNDLE-002 |
| `src/Infrastructure/Symfony/DependencyInjection/Compiler/SharedRangesSecretPass.php` | FR-BUNDLE-002, FR-CATALOG-004 |
| `src/Infrastructure/Symfony/DependencyInjection/Compiler/UiRequirementsPass.php` | FR-BUNDLE-002, FR-ADMIN-002 |
| `src/Infrastructure/Symfony/DependencyInjection/ConfigurationTree.php` | FR-BUNDLE-001, FR-BUNDLE-002 |
| `src/Infrastructure/Symfony/DependencyInjection/PolicyDefinitions.php` | FR-BUNDLE-001, FR-ALLOW-001, FR-AUDIT-001 |
| `src/Infrastructure/Symfony/DependencyInjection/PolicyFactory.php` | FR-BUNDLE-001, FR-BUNDLE-002 |
| `src/Infrastructure/Symfony/DependencyInjection/RdnsDefinitions.php` | FR-BUNDLE-001, FR-RDNS-001 |
| `src/Infrastructure/Symfony/DependencyInjection/ServiceDefinitions.php` | FR-BUNDLE-001, FR-BUNDLE-002 |
| `src/Infrastructure/Symfony/Form/FormProfile.php` | FR-BUNDLE-001 |
| `src/NowoAiGuardBundle.php` | FR-BUNDLE-001 |

## Model and settings

| Source file | Requirement IDs |
| --- | --- |
| `src/Application/Policy/SettingsManager.php` | FR-MODEL-002 |
| `src/Bridge/RuntimeSetting/AiGuardSettingValidator.php` | FR-MODEL-002 |
| `src/Bridge/RuntimeSetting/RuntimeSettingConfigProvider.php` | FR-MODEL-002 |
| `src/Bridge/RuntimeSetting/RuntimeSettingSettingsWriter.php` | FR-MODEL-002 |
| `src/Domain/Exception/AiGuardException.php` | FR-MODEL-001 |
| `src/Domain/Exception/InvalidValueException.php` | FR-MODEL-001 |
| `src/Domain/Exception/SettingException.php` | FR-MODEL-002 |
| `src/Domain/Model/Action.php` | FR-MODEL-001 |
| `src/Domain/Model/AiGuardSettings.php` | FR-MODEL-002 |
| `src/Domain/Model/Band.php` | FR-MODEL-001, FR-CLASSIFY-002 |
| `src/Domain/Model/Confidence.php` | FR-MODEL-001, FR-CLASSIFY-002 |
| `src/Domain/Model/Decision.php` | FR-MODEL-001 |
| `src/Domain/Model/DecisionId.php` | FR-MODEL-001 |
| `src/Domain/Model/Mode.php` | FR-MODEL-001 |
| `src/Domain/Model/Purpose.php` | FR-MODEL-001 |
| `src/Domain/Model/ReasonCode.php` | FR-MODEL-001 |
| `src/Domain/Model/RequestFacts.php` | FR-MODEL-001 |
| `src/Domain/Model/Signal.php` | FR-MODEL-001, FR-CLASSIFY-002 |
| `src/Domain/Model/SignalKind.php` | FR-MODEL-001, FR-CLASSIFY-002 |
| `src/Domain/Model/Stage.php` | FR-MODEL-001 |
| `src/Domain/Model/TenantRef.php` | FR-MODEL-001 |
| `src/Domain/Model/Verdict.php` | FR-MODEL-001 |
| `src/Domain/Model/VerdictClass.php` | FR-MODEL-001 |
| `src/Domain/Model/ZoneId.php` | FR-MODEL-001 |
| `src/Domain/Port/AiGuardConfigProviderInterface.php` | FR-MODEL-002 |
| `src/Domain/Port/AiGuardSettingsWriterInterface.php` | FR-MODEL-002 |
| `src/Infrastructure/Support/ReadOnlySettingsWriter.php` | FR-MODEL-002 |
| `src/Infrastructure/Support/StaticConfigProvider.php` | FR-MODEL-002 |

## Catalog

| Source file | Requirement IDs |
| --- | --- |
| `src/Application/Catalog/CatalogStatus.php` | FR-CATALOG-002 |
| `src/Application/Catalog/CatalogSync.php` | FR-CATALOG-002 |
| `src/Application/Catalog/PlausibilityGate.php` | FR-CATALOG-002 |
| `src/Application/Catalog/RangesBase.php` | FR-CATALOG-004 |
| `src/Application/Catalog/RangesParser.php` | FR-CATALOG-002 |
| `src/Application/Catalog/SourceStatus.php` | FR-CATALOG-002 |
| `src/Application/Catalog/SyncReport.php` | FR-CATALOG-002 |
| `src/Application/Catalog/TomlSubsetReader.php` | FR-CATALOG-002 |
| `src/Domain/Catalog/CatalogEntry.php` | FR-CATALOG-001 |
| `src/Domain/Catalog/CatalogSnapshot.php` | FR-CATALOG-001 |
| `src/Domain/Catalog/CatalogState.php` | FR-CATALOG-001 |
| `src/Domain/Catalog/Cidr.php` | FR-CATALOG-001 |
| `src/Domain/Catalog/IpRangeSet.php` | FR-CATALOG-001 |
| `src/Domain/Catalog/RangeSource.php` | FR-CATALOG-001 |
| `src/Domain/Catalog/SourceRanges.php` | FR-CATALOG-001 |
| `src/Domain/Exception/CatalogException.php` | FR-CATALOG-001 |
| `src/Domain/Exception/SnapshotException.php` | FR-CATALOG-004 |
| `src/Domain/Port/CatalogDataInterface.php` | FR-CATALOG-001 |
| `src/Domain/Port/CatalogSnapshotProviderInterface.php` | FR-CATALOG-001 |
| `src/Domain/Port/RangesFetcherInterface.php` | FR-CATALOG-002 |
| `src/Domain/Port/RangesStoreInterface.php` | FR-CATALOG-003 |
| `src/Domain/Port/SharedRangesStoreInterface.php` | FR-CATALOG-004 |
| `src/Infrastructure/Catalog/CacheRangesStore.php` | FR-CATALOG-004 |
| `src/Infrastructure/Catalog/CompiledSnapshotProvider.php` | FR-CATALOG-003 |
| `src/Infrastructure/Catalog/JsonFileRangesStore.php` | FR-CATALOG-003 |
| `src/Infrastructure/Catalog/PackageCatalogData.php` | FR-CATALOG-001 |
| `src/Infrastructure/Catalog/RangesJsonCodec.php` | FR-CATALOG-003 |
| `src/Infrastructure/Http/GuardedRangesFetcher.php` | FR-CATALOG-002 |
| `src/Infrastructure/Support/DisabledRangesFetcher.php` | FR-CATALOG-002 |

## Reverse DNS

| Source file | Requirement IDs |
| --- | --- |
| `src/Application/Rdns/RdnsAddress.php` | FR-RDNS-002 |
| `src/Application/Rdns/RdnsCandidateCapture.php` | FR-RDNS-001 |
| `src/Application/Rdns/RdnsVerifier.php` | FR-RDNS-002 |
| `src/Domain/Event/AiRdnsVerified.php` | FR-EVENT-001, FR-RDNS-002 |
| `src/Domain/Exception/RdnsException.php` | FR-RDNS-002 |
| `src/Domain/Port/RdnsCandidateStoreInterface.php` | FR-RDNS-001 |
| `src/Domain/Port/RdnsRunLockInterface.php` | FR-RDNS-001 |
| `src/Domain/Port/ReverseDnsResolverInterface.php` | FR-RDNS-002 |
| `src/Domain/Rdns/RdnsCandidate.php` | FR-RDNS-001 |
| `src/Domain/Rdns/RdnsReport.php` | FR-RDNS-002 |
| `src/Infrastructure/Dbal/DbalRdnsCandidateStore.php` | FR-RDNS-001 |
| `src/Infrastructure/Doctrine/Entity/AiGuardRdnsCandidate.php` | FR-RDNS-001 |
| `src/Infrastructure/Doctrine/Entity/AiGuardRdnsNegative.php` | FR-RDNS-001 |
| `src/Infrastructure/Rdns/DnsResolver.php` | FR-RDNS-002 |
| `src/Infrastructure/Rdns/DnsTransportInterface.php` | FR-RDNS-002 |
| `src/Infrastructure/Rdns/FileRunLock.php` | FR-RDNS-001 |
| `src/Infrastructure/Rdns/SocketDnsTransport.php` | FR-RDNS-002 |
| `src/Infrastructure/Symfony/Command/RdnsVerifyCommand.php` | FR-RDNS-002, FR-CONSOLE-001 |
| `src/Resources/config/doctrine/AiGuardRdnsCandidate.orm.xml` | FR-RDNS-001, FR-STORAGE-001 |
| `src/Resources/config/doctrine/AiGuardRdnsNegative.orm.xml` | FR-RDNS-001, FR-STORAGE-001 |

## Classification

| Source file | Requirement IDs |
| --- | --- |
| `src/Application/RequestClassifier.php` | FR-CLASSIFY-001, FR-CLASSIFY-002 |
| `src/Domain/Port/DetectorInterface.php` | FR-CLASSIFY-002 |
| `src/Infrastructure/Symfony/Attribute/AsAiGuardDetector.php` | FR-CLASSIFY-002 |

## Policy

| Source file | Requirement IDs |
| --- | --- |
| `src/Application/PolicyEvaluator.php` | FR-POLICY-002 |
| `src/Domain/Policy/PolicySet.php` | FR-POLICY-001, FR-POLICY-002 |
| `src/Domain/Policy/Rule.php` | FR-POLICY-001, FR-POLICY-002 |
| `src/Domain/Policy/RuleCondition.php` | FR-POLICY-001, FR-POLICY-002 |
| `src/Domain/Policy/Scoring.php` | FR-POLICY-001, FR-POLICY-002 |
| `src/Domain/Policy/TenantPolicyOverride.php` | FR-POLICY-002 |
| `src/Domain/Policy/Zone.php` | FR-POLICY-001, FR-POLICY-002 |
| `src/Domain/Policy/ZoneMatcher.php` | FR-POLICY-001, FR-POLICY-002 |
| `src/Domain/Port/TenantPolicyProviderInterface.php` | FR-POLICY-002 |
| `src/Domain/Port/TenantResolverInterface.php` | FR-POLICY-002 |
| `src/Infrastructure/Support/InstanceTenantPolicy.php` | FR-POLICY-002 |
| `src/Infrastructure/Symfony/Attribute/AiGuardZone.php` | FR-POLICY-001 |

## Allow entries

| Source file | Requirement IDs |
| --- | --- |
| `src/Application/Policy/AllowPrefixKey.php` | FR-ALLOW-001 |
| `src/Application/Policy/AllowlistManager.php` | FR-ALLOW-001 |
| `src/Domain/Allow/AllowEntry.php` | FR-ALLOW-001 |
| `src/Domain/Allow/AllowEntryException.php` | FR-ALLOW-001 |
| `src/Domain/Allow/AllowEntryFilter.php` | FR-ALLOW-001 |
| `src/Domain/Allow/AllowEntryKind.php` | FR-ALLOW-001 |
| `src/Domain/Allow/AllowEntryPage.php` | FR-ALLOW-001 |
| `src/Domain/Allow/AllowEntrySource.php` | FR-ALLOW-001 |
| `src/Domain/Allow/AllowEntryStatus.php` | FR-ALLOW-001 |
| `src/Domain/Allow/AllowSnapshot.php` | FR-ALLOW-002 |
| `src/Domain/Allow/AllowSnapshotEntry.php` | FR-ALLOW-002 |
| `src/Domain/Policy/Allowlist.php` | FR-POLICY-002 |
| `src/Domain/Port/AllowEntriesStoreInterface.php` | FR-ALLOW-001 |
| `src/Domain/Port/AllowSnapshotProviderInterface.php` | FR-ALLOW-002 |
| `src/Domain/Port/AllowSnapshotWriterInterface.php` | FR-ALLOW-002 |
| `src/Infrastructure/Allowlist/AllowSnapshotFile.php` | FR-ALLOW-002 |
| `src/Infrastructure/Allowlist/AllowSnapshotWriter.php` | FR-ALLOW-002 |
| `src/Infrastructure/Allowlist/CompiledAllowSnapshotProvider.php` | FR-ALLOW-002 |
| `src/Infrastructure/Dbal/DbalAllowEntriesStore.php` | FR-ALLOW-001 |
| `src/Infrastructure/Doctrine/Entity/AiGuardAllowEntry.php` | FR-ALLOW-001 |
| `src/Infrastructure/Symfony/Command/AllowlistAddCommand.php` | FR-ALLOW-001, FR-CONSOLE-002 |
| `src/Infrastructure/Symfony/Command/AllowlistCompileCommand.php` | FR-ALLOW-002, FR-CONSOLE-002 |
| `src/Infrastructure/Symfony/Command/AllowlistListCommand.php` | FR-ALLOW-001, FR-CONSOLE-002 |
| `src/Infrastructure/Symfony/Command/AllowlistRevokeCommand.php` | FR-ALLOW-001, FR-CONSOLE-002 |
| `src/Infrastructure/Symfony/Form/AllowEntryFilterType.php` | FR-ALLOW-001, FR-ADMIN-003 |
| `src/Infrastructure/Symfony/Form/AllowEntryType.php` | FR-ALLOW-001 |
| `src/Resources/config/doctrine/AiGuardAllowEntry.orm.xml` | FR-ALLOW-001, FR-STORAGE-001 |

## Edge

| Source file | Requirement IDs |
| --- | --- |
| `src/Application/GuardOutcome.php` | FR-EDGE-001 |
| `src/Application/GuardRequest.php` | FR-EDGE-001, FR-POLICY-001 |
| `src/Infrastructure/Symfony/Http/AiGuardListener.php` | FR-EDGE-001 |
| `src/Infrastructure/Symfony/Http/BlockedResponseFactory.php` | FR-EDGE-002 |
| `src/Infrastructure/Symfony/Http/RequestFactsFactory.php` | FR-EDGE-003 |
| `src/Resources/views/blocked.html.twig` | FR-EDGE-002 |

## Challenge

| Source file | Requirement IDs |
| --- | --- |
| `src/Application/Challenge/ChallengeGate.php` | FR-CHALLENGE-001 |
| `src/Application/Challenge/PassIssuer.php` | FR-CHALLENGE-004 |
| `src/Application/Challenge/ReturnPath.php` | FR-CHALLENGE-002 |
| `src/Bridge/Altcha/AltchaChallengeProvider.php` | FR-CHALLENGE-003 |
| `src/Domain/Challenge/ChallengeContext.php` | FR-CHALLENGE-002 |
| `src/Domain/Challenge/PassBinding.php` | FR-CHALLENGE-004 |
| `src/Domain/Challenge/PassToken.php` | FR-CHALLENGE-004 |
| `src/Domain/Event/AiChallengeIssued.php` | FR-EVENT-001, FR-CHALLENGE-001 |
| `src/Domain/Event/AiChallengePassed.php` | FR-EVENT-001, FR-CHALLENGE-004 |
| `src/Domain/Exception/ChallengeException.php` | FR-CHALLENGE-001 |
| `src/Domain/Policy/ZoneChallenge.php` | FR-CHALLENGE-001 |
| `src/Domain/Port/ChallengeProviderInterface.php` | FR-CHALLENGE-003 |
| `src/Domain/Port/PassTokenCodecInterface.php` | FR-CHALLENGE-004 |
| `src/Infrastructure/Challenge/HmacPassTokenCodec.php` | FR-CHALLENGE-004 |
| `src/Infrastructure/Symfony/Controller/ChallengeController.php` | FR-CHALLENGE-003 |
| `src/Infrastructure/Symfony/Form/ChallengeType.php` | FR-CHALLENGE-002 |
| `src/Infrastructure/Symfony/Http/ChallengeRateLimiter.php` | FR-CHALLENGE-003 |
| `src/Infrastructure/Symfony/Http/ChallengeResponseFactory.php` | FR-CHALLENGE-002 |
| `src/Resources/views/challenge.html.twig` | FR-CHALLENGE-002 |

## Appeals and personal data

| Source file | Requirement IDs |
| --- | --- |
| `src/Application/Appeal/AppealKeys.php` | FR-APPEAL-001 |
| `src/Application/Appeal/AppealReviewer.php` | FR-APPEAL-003 |
| `src/Application/Appeal/AppealSubmitter.php` | FR-APPEAL-001 |
| `src/Domain/Appeal/Appeal.php` | FR-APPEAL-002 |
| `src/Domain/Appeal/AppealException.php` | FR-APPEAL-002 |
| `src/Domain/Appeal/AppealFilter.php` | FR-APPEAL-003 |
| `src/Domain/Appeal/AppealPage.php` | FR-APPEAL-003 |
| `src/Domain/Appeal/AppealStatus.php` | FR-APPEAL-002 |
| `src/Domain/Appeal/RuleAcceptance.php` | FR-APPEAL-003 |
| `src/Domain/Event/AiAppealResolved.php` | FR-EVENT-001, FR-APPEAL-003 |
| `src/Domain/Event/AiAppealSubmitted.php` | FR-EVENT-001, FR-APPEAL-001 |
| `src/Domain/PersonalData/PersonalDataReport.php` | FR-PRIVACY-001 |
| `src/Domain/PersonalData/PersonalDataSubject.php` | FR-PRIVACY-001 |
| `src/Domain/Port/AiGuardPersonalDataInterface.php` | FR-PRIVACY-001 |
| `src/Domain/Port/AppealStoreInterface.php` | FR-APPEAL-002 |
| `src/Infrastructure/Dbal/DbalAppealStore.php` | FR-APPEAL-002 |
| `src/Infrastructure/Dbal/DbalPersonalData.php` | FR-PRIVACY-001 |
| `src/Infrastructure/Doctrine/Entity/AiGuardAppeal.php` | FR-APPEAL-002 |
| `src/Infrastructure/Symfony/Command/PersonalDataCommand.php` | FR-PRIVACY-001, FR-CONSOLE-002 |
| `src/Infrastructure/Symfony/Controller/AppealAdminController.php` | FR-APPEAL-003 |
| `src/Infrastructure/Symfony/Controller/AppealController.php` | FR-APPEAL-001 |
| `src/Infrastructure/Symfony/Form/AppealDecisionType.php` | FR-APPEAL-003 |
| `src/Infrastructure/Symfony/Form/AppealFilterType.php` | FR-APPEAL-003 |
| `src/Infrastructure/Symfony/Form/AppealType.php` | FR-APPEAL-001 |
| `src/Infrastructure/Symfony/Http/AppealLinker.php` | FR-APPEAL-001 |
| `src/Infrastructure/Symfony/Http/AppealRateLimiter.php` | FR-APPEAL-001 |
| `src/Infrastructure/Symfony/View/AppealPages.php` | FR-APPEAL-001 |
| `src/Resources/config/doctrine/AiGuardAppeal.orm.xml` | FR-APPEAL-002, FR-STORAGE-001 |
| `src/Resources/views/admin/appeal.html.twig` | FR-APPEAL-003 |
| `src/Resources/views/admin/appeals.html.twig` | FR-APPEAL-003 |
| `src/Resources/views/appeal.html.twig` | FR-APPEAL-001 |

## Admin pages

| Source file | Requirement IDs |
| --- | --- |
| `src/Application/Admin/Overview.php` | FR-ADMIN-002 |
| `src/Application/Admin/OverviewReport.php` | FR-ADMIN-002 |
| `src/Application/Policy/PolicyAuditor.php` | FR-AUDIT-001 |
| `src/Bridge/AuditKit/AuditKitAuditSink.php` | FR-AUDIT-001 |
| `src/Domain/Audit/AuditEntry.php` | FR-AUDIT-001 |
| `src/Domain/Decision/DailyAggregate.php` | FR-ADMIN-002 |
| `src/Domain/Decision/DecisionCursor.php` | FR-ADMIN-002 |
| `src/Domain/Decision/DecisionFilter.php` | FR-ADMIN-002 |
| `src/Domain/Decision/DecisionPage.php` | FR-ADMIN-002 |
| `src/Domain/Decision/StoredDecision.php` | FR-ADMIN-002 |
| `src/Domain/Event/AiPolicyChanged.php` | FR-EVENT-001, FR-AUDIT-001 |
| `src/Domain/Model/ActorRef.php` | FR-ADMIN-001 |
| `src/Domain/Model/AiGuardAction.php` | FR-ADMIN-001 |
| `src/Domain/Port/ActorResolverInterface.php` | FR-ADMIN-001 |
| `src/Domain/Port/AiGuardAccessCheckerInterface.php` | FR-ADMIN-001 |
| `src/Domain/Port/AiGuardAuditSinkInterface.php` | FR-AUDIT-001 |
| `src/Domain/Port/DecisionReaderInterface.php` | FR-ADMIN-002 |
| `src/Infrastructure/Dbal/DbalDecisionReader.php` | FR-ADMIN-002 |
| `src/Infrastructure/Support/NullDecisionReader.php` | FR-ADMIN-002 |
| `src/Infrastructure/Support/PsrLogAuditSink.php` | FR-AUDIT-001 |
| `src/Infrastructure/Symfony/Command/CliActor.php` | FR-ADMIN-001, FR-CONSOLE-001 |
| `src/Infrastructure/Symfony/Controller/AdminController.php` | FR-ADMIN-002 |
| `src/Infrastructure/Symfony/Controller/PolicyController.php` | FR-ADMIN-003 |
| `src/Infrastructure/Symfony/Controller/SimulatorController.php` | FR-ADMIN-004 |
| `src/Infrastructure/Symfony/Event/AiGuardAccessCheckEvent.php` | FR-ADMIN-001 |
| `src/Infrastructure/Symfony/Event/AiGuardEvents.php` | FR-ADMIN-001 |
| `src/Infrastructure/Symfony/Form/ConfirmChangeType.php` | FR-ADMIN-003 |
| `src/Infrastructure/Symfony/Form/DecisionFilterType.php` | FR-ADMIN-002 |
| `src/Infrastructure/Symfony/Form/SimulatorType.php` | FR-ADMIN-004 |
| `src/Infrastructure/Symfony/Routing/AiGuardRouteLoader.php` | FR-ADMIN-002, FR-CHALLENGE-003, FR-APPEAL-001 |
| `src/Infrastructure/Symfony/Security/AiGuardGuard.php` | FR-ADMIN-001 |
| `src/Infrastructure/Symfony/Security/AllowAllAccessChecker.php` | FR-ADMIN-001 |
| `src/Infrastructure/Symfony/Security/ConfigurableAiGuardAccessChecker.php` | FR-ADMIN-001 |
| `src/Infrastructure/Symfony/Security/SecurityActorResolver.php` | FR-ADMIN-001 |
| `src/Infrastructure/Symfony/View/AdminPages.php` | FR-ADMIN-002 |
| `src/Infrastructure/Symfony/View/PolicyPages.php` | FR-ADMIN-003 |
| `src/Resources/views/admin/_form_fragment.html.twig` | FR-ADMIN-003 |
| `src/Resources/views/admin/_preview.html.twig` | FR-ADMIN-003 |
| `src/Resources/views/admin/_read_only_fragment.html.twig` | FR-ADMIN-003 |
| `src/Resources/views/admin/_read_only_hint.html.twig` | FR-ADMIN-003 |
| `src/Resources/views/admin/allowlist.html.twig` | FR-ADMIN-003 |
| `src/Resources/views/admin/catalog.html.twig` | FR-ADMIN-002 |
| `src/Resources/views/admin/decision.html.twig` | FR-ADMIN-002 |
| `src/Resources/views/admin/decisions.html.twig` | FR-ADMIN-002 |
| `src/Resources/views/admin/form.html.twig` | FR-ADMIN-003 |
| `src/Resources/views/admin/overview.html.twig` | FR-ADMIN-002 |
| `src/Resources/views/admin/read_only.html.twig` | FR-ADMIN-003 |
| `src/Resources/views/admin/settings.html.twig` | FR-ADMIN-003 |
| `src/Resources/views/admin/simulator.html.twig` | FR-ADMIN-004 |
| `src/Resources/views/admin/zone.html.twig` | FR-ADMIN-003 |
| `src/Resources/views/admin/zones.html.twig` | FR-ADMIN-003 |

## Decisions and storage

| Source file | Requirement IDs |
| --- | --- |
| `src/Application/DecisionRecordFactory.php` | FR-DECISION-001 |
| `src/Application/Purger.php` | FR-STORAGE-001 |
| `src/Application/Sampler.php` | FR-DECISION-001 |
| `src/Bridge/Messenger/MessengerDecisionSink.php` | FR-DECISION-002 |
| `src/Bridge/Messenger/RecordAiGuardDecision.php` | FR-DECISION-002 |
| `src/Bridge/Messenger/RecordAiGuardDecisionHandler.php` | FR-DECISION-002 |
| `src/Domain/Decision/DecisionRecord.php` | FR-DECISION-001 |
| `src/Domain/Model/DecisionReference.php` | FR-STORAGE-001, FR-DECISION-001 |
| `src/Domain/Port/CatalogStateStoreInterface.php` | FR-STORAGE-001 |
| `src/Domain/Port/DecisionReferenceBackfillInterface.php` | FR-STORAGE-001, FR-DECISION-001 |
| `src/Domain/Port/DecisionSinkInterface.php` | FR-DECISION-002 |
| `src/Domain/Port/DecisionStoreInterface.php` | FR-DECISION-002 |
| `src/Domain/Port/IdGeneratorInterface.php` | FR-DECISION-001 |
| `src/Domain/Port/WriteRunnerInterface.php` | FR-CONCURRENCY-001 |
| `src/Infrastructure/Dbal/ConnectionOnlyRegistry.php` | FR-CONCURRENCY-001 |
| `src/Infrastructure/Dbal/DbalCatalogStateStore.php` | FR-STORAGE-001 |
| `src/Infrastructure/Dbal/DbalDecisionStore.php` | FR-STORAGE-001 |
| `src/Infrastructure/Dbal/DbalWriteRunner.php` | FR-CONCURRENCY-001 |
| `src/Infrastructure/Dbal/TableNames.php` | FR-STORAGE-001 |
| `src/Infrastructure/Doctrine/Entity/AiGuardCatalogState.php` | FR-STORAGE-001 |
| `src/Infrastructure/Doctrine/Entity/AiGuardDailyStat.php` | FR-STORAGE-001 |
| `src/Infrastructure/Doctrine/Entity/AiGuardDecision.php` | FR-STORAGE-001 |
| `src/Infrastructure/Doctrine/SchemaMetadataListener.php` | FR-STORAGE-001 |
| `src/Infrastructure/Support/NullCatalogStateStore.php` | FR-DECISION-002 |
| `src/Infrastructure/Support/NullDecisionSink.php` | FR-DECISION-002 |
| `src/Infrastructure/Support/NullDecisionStore.php` | FR-DECISION-002 |
| `src/Infrastructure/Support/StoreDecisionSink.php` | FR-DECISION-002 |
| `src/Infrastructure/Support/UuidIdGenerator.php` | FR-DECISION-001 |
| `src/Infrastructure/Symfony/Command/BackfillReferenceCommand.php` | FR-STORAGE-001, FR-DECISION-001, FR-CONSOLE-002 |
| `src/Resources/config/doctrine/AiGuardCatalogState.orm.xml` | FR-STORAGE-001 |
| `src/Resources/config/doctrine/AiGuardDailyStat.orm.xml` | FR-STORAGE-001 |
| `src/Resources/config/doctrine/AiGuardDecision.orm.xml` | FR-STORAGE-001 |

## Events and console

| Source file | Requirement IDs |
| --- | --- |
| `src/Domain/Event/AiCatalogSyncFailed.php` | FR-EVENT-001 |
| `src/Domain/Event/AiCatalogUpdated.php` | FR-EVENT-001 |
| `src/Domain/Event/AiPolicyEnforced.php` | FR-EVENT-001 |
| `src/Domain/Event/AiTrafficClassified.php` | FR-EVENT-001 |
| `src/Infrastructure/Symfony/Command/CatalogImportCommand.php` | FR-CONSOLE-001 |
| `src/Infrastructure/Symfony/Command/CatalogStatusCommand.php` | FR-CONSOLE-001 |
| `src/Infrastructure/Symfony/Command/CatalogSyncCommand.php` | FR-CONSOLE-001 |
| `src/Infrastructure/Symfony/Command/ClassifyCommand.php` | FR-CONSOLE-001 |
| `src/Infrastructure/Symfony/Command/CommandExit.php` | FR-CONSOLE-001, FR-CONCURRENCY-001 |
| `src/Infrastructure/Symfony/Command/PurgeCommand.php` | FR-CONSOLE-001 |

## Translations

| Source file | Requirement IDs |
| --- | --- |
| `src/Resources/translations/NowoAiGuardBundle.ca.yaml` | FR-I18N-001 |
| `src/Resources/translations/NowoAiGuardBundle.de.yaml` | FR-I18N-001 |
| `src/Resources/translations/NowoAiGuardBundle.en.yaml` | FR-I18N-001 |
| `src/Resources/translations/NowoAiGuardBundle.es.yaml` | FR-I18N-001 |
| `src/Resources/translations/NowoAiGuardBundle.eu.yaml` | FR-I18N-001 |
| `src/Resources/translations/NowoAiGuardBundle.fr.yaml` | FR-I18N-001 |
| `src/Resources/translations/NowoAiGuardBundle.gl.yaml` | FR-I18N-001 |
| `src/Resources/translations/NowoAiGuardBundle.it.yaml` | FR-I18N-001 |
| `src/Resources/translations/NowoAiGuardBundle.nl.yaml` | FR-I18N-001 |
| `src/Resources/translations/NowoAiGuardBundle.pt.yaml` | FR-I18N-001 |

## Coverage summary

| Category | Files |
| --- | --- |
| Bundle and DI | 15 |
| Model and settings | 28 |
| Catalog | 29 |
| Reverse DNS | 20 |
| Classification | 3 |
| Policy | 12 |
| Allow entries | 27 |
| Edge | 6 |
| Challenge | 19 |
| Appeals and personal data | 31 |
| Admin pages | 51 |
| Decisions and storage | 32 |
| Events and console | 10 |
| Translations | 10 |
| **Total** | **293** |
