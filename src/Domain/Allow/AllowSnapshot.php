<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Domain\Allow;

use Nowo\AiGuardBundle\Domain\Catalog\Cidr;
use Nowo\AiGuardBundle\Domain\Catalog\IpRangeSet;
use Nowo\AiGuardBundle\Domain\Exception\InvalidValueException;
use Nowo\AiGuardBundle\Domain\Model\Verdict;
use Nowo\AiGuardBundle\Domain\Model\VerdictClass;

/**
 * The database allow entries in force, compiled for the request path (0.2 S2, Q-AG2-3): looked up in memory, never a
 * query. Checked after the configured allowlist. A spoofed bot is never allowed; prefix and network entries cover any
 * other verdict, operator entries verified verdicts only. Expired entries stop matching at their expiry, without a
 * recompile. Immutable: a new file gives a new snapshot.
 */
final readonly class AllowSnapshot
{
    /** @var array<string, list<AllowSnapshotEntry>> prefix entries by HMAC */
    private array $prefixes;

    /** @var array<string, list<AllowSnapshotEntry>> operator entries by operator id */
    private array $operators;

    /** @var list<array{0: IpRangeSet, 1: AllowSnapshotEntry}> */
    private array $networks;

    /**
     * @param list<AllowSnapshotEntry> $entries a malformed CIDR entry is skipped
     */
    public function __construct(public array $entries = [], public string $version = '')
    {
        $prefixes  = [];
        $operators = [];
        $networks  = [];
        foreach ($entries as $entry) {
            if ($entry->kind === AllowEntryKind::Prefix) {
                $prefixes[$entry->value][] = $entry;
            } elseif ($entry->kind === AllowEntryKind::Operator) {
                $operators[$entry->value][] = $entry;
            } else {
                try {
                    $networks[] = [new IpRangeSet([Cidr::parse($entry->value)]), $entry];
                } catch (InvalidValueException) {
                    continue;
                }
            }
        }
        $this->prefixes  = $prefixes;
        $this->operators = $operators;
        $this->networks  = $networks;
    }

    /**
     * Whether any prefix entry exists (the request path computes the client's prefix key only then).
     */
    public function hasPrefixes(): bool
    {
        return $this->prefixes !== [];
    }

    /**
     * The entry that allows the request, or null.
     *
     * @param string|null $prefixKey the HMAC of the client's /24 or /48 (null when there are no prefix entries)
     * @param int $now Unix time
     */
    public function match(Verdict $verdict, string $clientIp, ?string $prefixKey, string $zone, ?string $tenant, int $now): ?AllowSnapshotEntry
    {
        if ($verdict->class === VerdictClass::SpoofedBot) {
            return null;
        }
        foreach ($prefixKey === null ? [] : $this->prefixes[$prefixKey] ?? [] as $entry) {
            if ($entry->covers($zone, $tenant, $now)) {
                return $entry;
            }
        }
        foreach ($this->networks as [$set, $entry]) {
            if ($entry->covers($zone, $tenant, $now) && $set->contains($clientIp)) {
                return $entry;
            }
        }
        if (!$verdict->isVerified() || $verdict->operatorId === null) {
            return null;
        }
        foreach ($this->operators[$verdict->operatorId] ?? [] as $entry) {
            if ($entry->covers($zone, $tenant, $now)) {
                return $entry;
            }
        }

        return null;
    }
}
