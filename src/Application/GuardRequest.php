<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Application;

use Nowo\AiGuardBundle\Application\Challenge\ChallengeGate;
use Nowo\AiGuardBundle\Application\Policy\AllowPrefixKey;
use Nowo\AiGuardBundle\Domain\Event\AiChallengeIssued;
use Nowo\AiGuardBundle\Domain\Event\AiPolicyEnforced;
use Nowo\AiGuardBundle\Domain\Event\AiTrafficClassified;
use Nowo\AiGuardBundle\Domain\Model\Action;
use Nowo\AiGuardBundle\Domain\Model\AiGuardSettings;
use Nowo\AiGuardBundle\Domain\Model\Band;
use Nowo\AiGuardBundle\Domain\Model\Confidence;
use Nowo\AiGuardBundle\Domain\Model\Decision;
use Nowo\AiGuardBundle\Domain\Model\DecisionId;
use Nowo\AiGuardBundle\Domain\Model\Mode;
use Nowo\AiGuardBundle\Domain\Model\Purpose;
use Nowo\AiGuardBundle\Domain\Model\ReasonCode;
use Nowo\AiGuardBundle\Domain\Model\RequestFacts;
use Nowo\AiGuardBundle\Domain\Model\Stage;
use Nowo\AiGuardBundle\Domain\Model\TenantRef;
use Nowo\AiGuardBundle\Domain\Model\Verdict;
use Nowo\AiGuardBundle\Domain\Model\VerdictClass;
use Nowo\AiGuardBundle\Domain\Policy\PolicySet;
use Nowo\AiGuardBundle\Domain\Policy\Zone;
use Nowo\AiGuardBundle\Domain\Port\AiGuardConfigProviderInterface;
use Nowo\AiGuardBundle\Domain\Port\AllowSnapshotProviderInterface;
use Nowo\AiGuardBundle\Domain\Port\CatalogSnapshotProviderInterface;
use Nowo\AiGuardBundle\Domain\Port\IdGeneratorInterface;
use Nowo\AiGuardBundle\Domain\Port\TenantPolicyProviderInterface;
use Nowo\AiGuardBundle\Domain\Port\TenantResolverInterface;
use Psr\Clock\ClockInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Throwable;

/**
 * The request-path use case (contract sections 4, 9, 10, 14.7): settings → exempt / zone / mode → tenant → classify →
 * evaluate → challenge pass (0.2 S3) → events. No database, no network, no lock: the catalog and the database allow entries come from their
 * in-memory snapshots, settings and tenant overrides from their ports. An internal error allows the request (fail-open) unless the zone is
 * `fail_closed` and enforcing. Stateless: everything it learns is returned.
 */
final readonly class GuardRequest
{
    /**
     * Creates the guard request.
     */
    public function __construct(
        private PolicySet $policy,
        private AiGuardConfigProviderInterface $config,
        private CatalogSnapshotProviderInterface $snapshots,
        private RequestClassifier $classifier,
        private PolicyEvaluator $evaluator,
        private TenantResolverInterface $tenants,
        private TenantPolicyProviderInterface $tenantPolicies,
        private IdGeneratorInterface $ids,
        private DecisionRecordFactory $records,
        private Sampler $sampler,
        private EventDispatcherInterface $events,
        private ClockInterface $clock,
        private LoggerInterface $logger = new NullLogger(),
        private AiGuardSettings $fallback = new AiGuardSettings(),
        private ?AllowSnapshotProviderInterface $allowEntries = null,
        private ?AllowPrefixKey $prefixKeys = null,
        private ?ChallengeGate $challenges = null,
    ) {
    }

    /**
     * Guards one request; null when it is not classified (global mode off, exempt path, zone off).
     *
     * @param bool $simulate classify and decide without events (the console simulator)
     * @param string|null $pass the challenge pass cookie of the request (0.2 S3)
     * @param bool $prefersHtml whether the client prefers HTML over JSON (whether a challenge can be shown)
     */
    public function guard(RequestFacts $facts, bool $simulate = false, ?string $pass = null, bool $prefersHtml = true): ?GuardOutcome
    {
        try {
            $settings = $this->config->settings();
        } catch (Throwable $exception) {
            // The configured values keep zones, modes and fail_closed in force (audit ZMG-L3).
            $this->logger->error('AI guard settings unavailable; using the configured values.', ['exception' => $exception::class]);
            $settings = $this->fallback;
        }
        if ($settings->mode === Mode::Off || $this->policy->isExempt($facts->path)) {
            return null;
        }
        $zone = $this->policy->zoneFor($facts->path, $facts->routeName, $facts->host, $facts->controller);
        $mode = $settings->modeOf($zone->id->value, $zone->mode);
        if ($mode === Mode::Off) {
            return null;
        }
        $id = $this->ids->decisionId();

        try {
            $facts    = $facts->withTenant($this->tenants->resolve($facts));
            $override = $facts->tenant instanceof TenantRef ? $this->tenantPolicies->forTenant($facts->tenant, $zone->id) : null;
            $verdict  = $this->classifier->classify($facts, $this->snapshots->current(), $zone->scoring);
            $entries  = $this->allowEntries?->current();
            $prefix   = $entries?->hasPrefixes() === true ? $this->prefixKeys?->keyOf($facts->clientIp) : null;
            $now      = $this->clock->now()->getTimestamp();
            $decision = $this->evaluator->evaluate($id, $zone, $mode, $verdict, $facts, $this->policy->allowlist, $override, $entries, $prefix, $now);
            $decision = $this->challenges?->settle($decision, $zone, $facts, $pass, $prefersHtml, $now) ?? $decision;
        } catch (Throwable $exception) {
            $decision = $this->failed($id, $zone, $mode, $exception);
        }
        if (!$simulate) {
            try {
                $this->dispatch($decision, $settings->eventSampleRate);
            } catch (Throwable $exception) {
                // A failing host listener never changes the decision (audit ZMG-L3).
                $this->logger->error('AI guard event listener failed; decision kept.', ['exception' => $exception::class]);
            }
        }

        try {
            $record = $this->records->build($decision, $facts, $settings->sampleRate);
        } catch (Throwable $exception) {
            $this->logger->error('AI guard decision record could not be built; decision kept.', ['exception' => $exception::class]);
            $record = null;
        }

        return new GuardOutcome($decision, $zone, $record);
    }

    /**
     * The decision when classification failed: allow and alert, or block in an enforcing `fail_closed` zone.
     */
    private function failed(DecisionId $id, Zone $zone, Mode $mode, Throwable $exception): Decision
    {
        $this->logger->error('AI guard classification failed.', ['zone' => $zone->id->value, 'exception' => $exception::class]);
        $verdict = new Verdict(VerdictClass::Unknown, null, null, null, Purpose::Unknown, new Confidence(0.0, Band::Low), ['ERROR'], Stage::Edge, 'unavailable', $this->clock->now());
        if ($zone->failClosed) {
            return new Decision($id, $zone->id, $verdict, $mode, $mode === Mode::Enforce ? Action::Block : Action::Log, Action::Block, ReasonCode::FailClosed, 'error');
        }

        return new Decision($id, $zone->id, $verdict, $mode, Action::Allow, Action::Allow, ReasonCode::FailOpen, 'error');
    }

    /**
     * Dispatches the events of a final decision (ids and codes only).
     */
    private function dispatch(Decision $decision, float $eventSampleRate): void
    {
        $verdict = $decision->verdict;
        if ($verdict->class !== VerdictClass::Unknown || $this->sampler->hit($eventSampleRate)) {
            $this->events->dispatch(new AiTrafficClassified($decision->id, $decision->zone, $verdict->class, $verdict->entryId, $verdict->operatorId, $verdict->purpose, $verdict->confidence->band, $decision->action, $verdict->catalogVersion));
        }
        if ($decision->action->interrupts() || $decision->wouldAction->interrupts()) {
            $this->events->dispatch(new AiPolicyEnforced($decision->id, $decision->zone, $decision->mode, $decision->action, $decision->wouldAction, $decision->reason, $decision->ruleRef));
        }
        if ($decision->challenges()) {
            $this->events->dispatch(new AiChallengeIssued($decision->id, $decision->zone, $verdict->class, $decision->reason, $decision->ruleRef));
        }
    }
}
