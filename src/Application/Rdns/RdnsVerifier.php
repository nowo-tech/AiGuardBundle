<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Application\Rdns;

use DateTimeImmutable;
use Nowo\AiGuardBundle\Application\Catalog\RangesBase;
use Nowo\AiGuardBundle\Domain\Catalog\CatalogEntry;
use Nowo\AiGuardBundle\Domain\Catalog\IpRangeSet;
use Nowo\AiGuardBundle\Domain\Catalog\RangeSource;
use Nowo\AiGuardBundle\Domain\Catalog\SourceRanges;
use Nowo\AiGuardBundle\Domain\Event\AiRdnsVerified;
use Nowo\AiGuardBundle\Domain\Exception\RdnsException;
use Nowo\AiGuardBundle\Domain\Port\CatalogDataInterface;
use Nowo\AiGuardBundle\Domain\Port\RangesStoreInterface;
use Nowo\AiGuardBundle\Domain\Port\RdnsCandidateStoreInterface;
use Nowo\AiGuardBundle\Domain\Port\RdnsRunLockInterface;
use Nowo\AiGuardBundle\Domain\Port\ReverseDnsResolverInterface;
use Nowo\AiGuardBundle\Domain\Rdns\RdnsReport;
use Psr\Clock\ClockInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

use function array_keys;
use function array_slice;
use function arsort;
use function count;
use function hash;
use function implode;
use function ksort;

/**
 * The reverse-DNS check of the sync and of `nowo:ai-guard:rdns:verify` (0.2.1, contract section 5.3, Q-AG2-7). Never
 * on the request path. For the oldest candidates of entries with documented DNS suffixes and no range feed: PTR of the
 * address ⇒ a name ending in one of the entry's suffixes at a label boundary ⇒ forward A / AAAA of that name must hold
 * the address (FCrDNS) ⇒ verified. Bounded: each lookup by the resolver's timeout, the run by `max_lookups` and
 * `run_budget`, the PTR names tried by {@see self::MAX_NAMES}. Every checked candidate is deleted; a failure (or an
 * unanswered lookup) keeps only a keyed hash of the address for `negative_ttl`. Verified addresses (the operator's
 * crawler hosts) go to the ranges store as the synthetic source `rdns:<entry id>`, one verification time per address,
 * dropped after `positive_ttl` and capped at `max_verified_per_entry` (newest kept). Stateless.
 */
final readonly class RdnsVerifier
{
    /** PTR names of one address that are followed (the rest are ignored). */
    public const MAX_NAMES = 3;

    /**
     * @param string $secret key of the negative hashes (`privacy.ip_hash_secret`)
     */
    public function __construct(
        private CatalogDataInterface $data,
        private RangesStoreInterface $ranges,
        private RdnsCandidateStoreInterface $candidates,
        private ReverseDnsResolverInterface $resolver,
        private EventDispatcherInterface $events,
        private ClockInterface $clock,
        private string $secret,
        private int $candidateTtl = 86_400,
        private int $positiveTtl = 604_800,
        private int $negativeTtl = 3_600,
        private int $maxLookups = 500,
        private int $runBudget = 60,
        private int $maxVerifiedPerEntry = 1_000,
        private LoggerInterface $logger = new NullLogger(),
        private ?RdnsRunLockInterface $lock = null,
    ) {
    }

    /**
     * Checks the oldest candidates within the budgets and stores the verified addresses.
     */
    public function run(): RdnsReport
    {
        if (!$this->lock instanceof RdnsRunLockInterface) {
            return $this->verify();
        }

        return $this->lock->exclusive($this->verify(...)) ?? new RdnsReport(locked: true);
    }

    /**
     * One run (under the lock when there is one).
     */
    private function verify(): RdnsReport
    {
        $start               = $this->clock->now();
        $entries             = $this->entries();
        [$verified, $before] = $this->stored($entries, $start->getTimestamp());
        $counts              = [];
        $lookups             = 0;
        $checked             = 0;
        $skipped             = 0;
        $out                 = false;
        foreach ($this->candidates->oldest($this->maxLookups) as $candidate) {
            if ($lookups >= $this->maxLookups || $this->clock->now()->getTimestamp() - $start->getTimestamp() >= $this->runBudget) {
                $out = true;

                break;
            }
            $entry = $entries[$candidate->entryId] ?? null;
            $hash  = RdnsAddress::negativeHash($this->secret, $candidate->entryId, $candidate->address);
            if (!$entry instanceof CatalogEntry || $candidate->firstSeen->getTimestamp() < $start->getTimestamp() - $this->candidateTtl
                || isset($verified[$candidate->entryId][$candidate->address]) || $this->candidates->isNegative($hash, $start)) {
                $this->candidates->delete($candidate->entryId, $candidate->address);
                ++$skipped;

                continue;
            }
            $result = $this->check($entry, $candidate->address, $lookups);
            if ($result === null) {
                $out = true;

                break;
            }
            ++$checked;
            $now = $this->clock->now();
            if ($result) {
                $verified[$entry->id][$candidate->address] = $now->getTimestamp();
                $counts[$entry->id]['verified']            = ($counts[$entry->id]['verified'] ?? 0) + 1;
            } else {
                $this->candidates->markNegative($hash, $entry->id, new DateTimeImmutable('@' . ($now->getTimestamp() + $this->negativeTtl)));
                $counts[$entry->id]['rejected'] = ($counts[$entry->id]['rejected'] ?? 0) + 1;
            }
            $this->candidates->delete($candidate->entryId, $candidate->address);
        }
        $verified = $this->capped($verified);
        $done     = 0;
        $rejected = 0;
        foreach ($counts as $count) {
            $done += $count['verified'] ?? 0;
            $rejected += $count['rejected'] ?? 0;
        }
        $expired = $before + $done - self::count($verified);
        if ($done > 0 || $expired > 0) {
            $this->save($verified);
        }
        foreach ($counts as $entryId => $count) {
            $this->events->dispatch(new AiRdnsVerified($entryId, $count['verified'] ?? 0, $count['rejected'] ?? 0, count($verified[$entryId] ?? [])));
        }

        return new RdnsReport($checked, $done, $rejected, $skipped, $lookups, $out, $expired);
    }

    /**
     * FCrDNS for one address: true verified, false failed (also an unanswered lookup), null when the lookup budget ran
     * out before a result (the candidate stays for the next run).
     */
    private function check(CatalogEntry $entry, string $address, int &$lookups): ?bool
    {
        try {
            ++$lookups;
            $names = $this->resolver->ptr($address);
            foreach (array_slice($names, 0, self::MAX_NAMES) as $name) {
                if (!RdnsAddress::inSuffixes($name, $entry->dnsSuffixes)) {
                    continue;
                }
                // A forward check is two queries, A and AAAA (audit ZNW-I4).
                if ($lookups + 2 > $this->maxLookups) {
                    return null;
                }
                $lookups += 2;
                foreach ($this->resolver->forward($name) as $forward) {
                    if (RdnsAddress::canonical($forward) === $address) {
                        return true;
                    }
                }
            }
        } catch (RdnsException $exception) {
            $this->logger->info('AI guard reverse-DNS lookup failed; address not verified.', ['entry' => $entry->id, 'code' => $exception->errorCode()]);
        }

        return false;
    }

    /**
     * The entries checked by reverse DNS, by id.
     *
     * @return array<string, CatalogEntry>
     */
    private function entries(): array
    {
        $entries = [];
        foreach ($this->data->entries() as $entry) {
            if ($entry->verifiesByReverseDns()) {
                $entries[$entry->id] = $entry;
            }
        }

        return $entries;
    }

    /**
     * The verified addresses in force (stored for an entry still checked by rDNS, younger than `positive_ttl`) and the
     * number stored.
     *
     * @param array<string, CatalogEntry> $entries
     *
     * @return array{0: array<string, array<string, int>>, 1: int}
     */
    private function stored(array $entries, int $now): array
    {
        $verified = [];
        $stored   = 0;
        foreach ($this->ranges->load() as $ranges) {
            $entryId = $ranges->source->rdnsEntry();
            if ($entryId === null) {
                continue;
            }
            foreach ($ranges->verifiedAt as $address => $at) {
                ++$stored;
                if (isset($entries[$entryId]) && $now - $at <= $this->positiveTtl) {
                    $verified[$entryId][$address] = $at;
                }
            }
        }

        return [$verified, $stored];
    }

    /**
     * The newest `max_verified_per_entry` addresses of every entry (plausibility gate of the synthetic source).
     *
     * @param array<string, array<string, int>> $verified
     *
     * @return array<string, array<string, int>>
     */
    private function capped(array $verified): array
    {
        foreach ($verified as $entryId => $addresses) {
            arsort($addresses);
            $verified[$entryId] = array_slice($addresses, 0, $this->maxVerifiedPerEntry, true);
        }

        return $verified;
    }

    /**
     * Writes the synthetic sources over the ranges as they are stored now (a sync may have replaced vendor ranges
     * meanwhile); an entry without verified addresses loses its source. Refuses over an emptied shared store.
     *
     * @param array<string, array<string, int>> $verified
     */
    private function save(array $verified): void
    {
        $now  = $this->clock->now();
        $base = RangesBase::load($this->ranges);
        if ($base === null) {
            // An emptied shared store: publishing only the synthetic sources would wipe every vendor range (ZPP-1).
            throw RangesBase::empty();
        }
        $ranges = [];
        foreach ($base as $url => $item) {
            if ($item->source->rdnsEntry() === null) {
                $ranges[$url] = $item;
            }
        }
        foreach ($verified as $entryId => $addresses) {
            ksort($addresses);
            $source = RangeSource::rdns($entryId);
            $lines  = [];
            foreach ($addresses as $address => $at) {
                $lines[] = $address . ' ' . $at;
            }
            $ranges[$source->url] = new SourceRanges($source, IpRangeSet::fromStrings(array_keys($addresses)), $now, hash('sha256', implode("\n", $lines)), $addresses);
        }
        $this->ranges->save($ranges);
    }

    /**
     * Number of verified addresses.
     *
     * @param array<string, array<string, int>> $verified
     */
    private static function count(array $verified): int
    {
        $total = 0;
        foreach ($verified as $addresses) {
            $total += count($addresses);
        }

        return $total;
    }
}
