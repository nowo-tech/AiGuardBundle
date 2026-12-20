<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Application\Policy;

use DateInterval;
use DateTimeZone;
use Nowo\AiGuardBundle\Domain\Allow\AllowEntry;
use Nowo\AiGuardBundle\Domain\Allow\AllowEntryException;
use Nowo\AiGuardBundle\Domain\Allow\AllowEntryKind;
use Nowo\AiGuardBundle\Domain\Allow\AllowEntrySource;
use Nowo\AiGuardBundle\Domain\Audit\AuditEntry;
use Nowo\AiGuardBundle\Domain\Catalog\Cidr;
use Nowo\AiGuardBundle\Domain\Event\AiPolicyChanged;
use Nowo\AiGuardBundle\Domain\Exception\InvalidValueException;
use Nowo\AiGuardBundle\Domain\Model\ActorRef;
use Nowo\AiGuardBundle\Domain\Model\TenantRef;
use Nowo\AiGuardBundle\Domain\Policy\Allowlist;
use Nowo\AiGuardBundle\Domain\Port\AllowEntriesStoreInterface;
use Nowo\AiGuardBundle\Domain\Port\AllowSnapshotWriterInterface;
use Nowo\AiGuardBundle\Domain\Port\CatalogDataInterface;
use Nowo\AiGuardBundle\Domain\Port\IdGeneratorInterface;
use Psr\Clock\ClockInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Throwable;

use function in_array;
use function mb_strlen;
use function preg_match;
use function preg_replace;
use function sprintf;
use function trim;

/**
 * Creates and revokes database allow entries (0.2 S2) for the admin pages and the console, with one validator: reason
 * (1–255 characters, one line) and expiry (1..`allowlist.max_days` days) required, zone among the configured ones or
 * every zone, an operator of the catalog, a network no wider than /8 or /16, a prefix taken from an address and kept
 * only as its stable-key HMAC. Each change is one write unit, then the audit entry with the actor, the snapshot
 * compile and `AiPolicyChanged` (after commit). A failing compile is logged: the scheduled compile catches up.
 * Stateless.
 */
final readonly class AllowlistManager
{
    /** Longest reason. */
    public const REASON_MAX = 255;

    /**
     * @param list<string> $zones configured zone ids
     * @param int $maxDays `allowlist.max_days`
     */
    public function __construct(
        private AllowEntriesStoreInterface $store,
        private AllowSnapshotWriterInterface $snapshot,
        private AllowPrefixKey $prefixKeys,
        private CatalogDataInterface $catalog,
        private IdGeneratorInterface $ids,
        private PolicyAuditor $auditor,
        private EventDispatcherInterface $events,
        private ClockInterface $clock,
        private array $zones,
        private int $maxDays = 90,
        private LoggerInterface $logger = new NullLogger(),
    ) {
    }

    /**
     * The longest expiry, in days.
     */
    public function maxDays(): int
    {
        return $this->maxDays;
    }

    /**
     * Validates and stores a new entry. `$value` is an IP address (`prefix`: its /24 or /48 is keyed), an operator id
     * or a CIDR.
     *
     * @throws AllowEntryException invalid field, duplicate, weak prefix key secret
     */
    public function create(AllowEntryKind $kind, string $value, ?string $zone, ?TenantRef $tenant, string $reason, int $days, ActorRef $actor, AllowEntrySource $source = AllowEntrySource::Manual, ?string $appealId = null): AllowEntry
    {
        $reason = $this->checked($reason, $days, $zone);
        $entry  = $this->build($kind, $this->normalize($kind, trim($value)), $zone, $tenant, $reason, $days, $actor, $source, $appealId);
        $this->store->create($entry, $entry->createdAt);
        $this->stored($entry);

        return $entry;
    }

    /**
     * Validates the prefix entry of an approved appeal (0.2 S4) without storing it: `$networkKey` is the stable key
     * the appeal kept (never an address). The caller stores it in the write unit of the approval, then calls
     * {@see self::stored()}.
     *
     * @throws AllowEntryException invalid field
     */
    public function forAppeal(string $networkKey, ?string $zone, ?TenantRef $tenant, string $reason, int $days, ActorRef $actor, string $appealId): AllowEntry
    {
        $reason = $this->checked($reason, $days, $zone);
        if (preg_match('/^[0-9a-f]{64}$/D', $networkKey) !== 1) {
            throw AllowEntryException::invalid('value');
        }

        return $this->build(AllowEntryKind::Prefix, $networkKey, $zone, $tenant, $reason, $days, $actor, AllowEntrySource::Appeal, $appealId);
    }

    /**
     * After an entry was stored and committed: the audit entry, the snapshot compile and `AiPolicyChanged`.
     */
    public function stored(AllowEntry $entry): void
    {
        $this->changed(new AuditEntry(AuditEntry::ALLOW_ENTRY_CREATE, $entry->createdBy, $entry->id, $entry->tenant, [], self::codes($entry)), $entry);
    }

    /**
     * The reason as stored (one line, 1–255 characters), after checking the expiry and the zone.
     *
     * @throws AllowEntryException invalid field
     */
    private function checked(string $reason, int $days, ?string $zone): string
    {
        $reason = trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $reason));
        if ($reason === '' || mb_strlen($reason) > self::REASON_MAX) {
            throw AllowEntryException::invalid('reason');
        }
        if ($days < 1 || $days > $this->maxDays) {
            throw AllowEntryException::invalid('expires');
        }
        if ($zone !== null && !in_array($zone, $this->zones, true)) {
            throw AllowEntryException::invalid('zone');
        }

        return $reason;
    }

    /**
     * A new entry from checked fields.
     */
    private function build(AllowEntryKind $kind, string $value, ?string $zone, ?TenantRef $tenant, string $reason, int $days, ActorRef $actor, AllowEntrySource $source, ?string $appealId): AllowEntry
    {
        $now = $this->clock->now();

        return new AllowEntry(
            $this->ids->rowId(),
            $kind,
            $value,
            $zone,
            $tenant?->value,
            $reason,
            $source,
            $appealId,
            $actor->id,
            $now,
            // @igor-ignore - DateTimeImmutable::add() returns a new value; nothing is mutated
            $now->add(new DateInterval(sprintf('P%dD', $days))),
        );
    }

    /**
     * Revokes an entry shown at `$version`.
     *
     * @throws AllowEntryException not found or stale
     */
    public function revoke(string $id, int $version, ActorRef $actor): AllowEntry
    {
        $entry = $this->store->revoke($id, $version, $actor->id, $this->clock->now());
        $this->changed(new AuditEntry(AuditEntry::ALLOW_ENTRY_REVOKE, $actor->id, $entry->id, $entry->tenant, self::codes($entry), ['revoked' => true]), $entry);

        return $entry;
    }

    /**
     * Audit, snapshot, event: after the write committed.
     */
    private function changed(AuditEntry $audit, AllowEntry $entry): void
    {
        $this->auditor->record($audit);
        try {
            $this->snapshot->compile();
        } catch (Throwable $exception) {
            $this->logger->error('AI guard allowlist snapshot not written; the scheduled compile will retry.', ['exception' => $exception::class]);
        }
        try {
            $this->events->dispatch(new AiPolicyChanged($audit->action, $entry->id, self::codes($entry)));
        } catch (Throwable $exception) {
            $this->logger->error('AI guard policy event listener failed; the change is kept.', ['exception' => $exception::class]);
        }
    }

    /**
     * The stored value of an entry.
     *
     * @throws AllowEntryException
     */
    private function normalize(AllowEntryKind $kind, string $value): string
    {
        if ($kind === AllowEntryKind::Prefix) {
            return $this->prefixKeys->keyOf($value) ?? throw AllowEntryException::invalid('value');
        }
        if ($kind === AllowEntryKind::Operator) {
            foreach ($this->catalog->entries() as $catalogEntry) {
                if ($catalogEntry->operatorId === $value) {
                    return $value;
                }
            }

            throw AllowEntryException::invalid('value');
        }
        try {
            $cidr = Cidr::parse($value);
        } catch (InvalidValueException) {
            throw AllowEntryException::invalid('value');
        }
        if ($cidr->prefix < ($cidr->isIpv6() ? Allowlist::MIN_PREFIX_V6 : Allowlist::MIN_PREFIX_V4)) {
            throw AllowEntryException::invalid('value');
        }

        return (string) $cidr;
    }

    /**
     * The audit codes of an entry: kind, zone, tenant, source, expiry, version; never the value.
     *
     * @return array<string, scalar|null>
     */
    private static function codes(AllowEntry $entry): array
    {
        return [
            'kind'       => $entry->kind->value,
            'zone'       => $entry->zone,
            'source'     => $entry->source->value,
            'expires_at' => $entry->expiresAt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'),
        ];
    }
}
