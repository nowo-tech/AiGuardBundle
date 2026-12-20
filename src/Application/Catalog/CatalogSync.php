<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Application\Catalog;

use DateTimeImmutable;
use Nowo\AiGuardBundle\Domain\Catalog\CatalogState;
use Nowo\AiGuardBundle\Domain\Catalog\Cidr;
use Nowo\AiGuardBundle\Domain\Catalog\IpRangeSet;
use Nowo\AiGuardBundle\Domain\Catalog\RangeSource;
use Nowo\AiGuardBundle\Domain\Catalog\SourceRanges;
use Nowo\AiGuardBundle\Domain\Event\AiCatalogSyncFailed;
use Nowo\AiGuardBundle\Domain\Event\AiCatalogUpdated;
use Nowo\AiGuardBundle\Domain\Exception\CatalogException;
use Nowo\AiGuardBundle\Domain\Port\CatalogDataInterface;
use Nowo\AiGuardBundle\Domain\Port\CatalogStateStoreInterface;
use Nowo\AiGuardBundle\Domain\Port\RangesFetcherInterface;
use Nowo\AiGuardBundle\Domain\Port\RangesStoreInterface;
use Psr\Clock\ClockInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

use function array_map;
use function array_values;
use function hash;
use function implode;
use function ksort;
use function sort;
use function substr;

/**
 * Keeps the vendor ranges current (contract section 17): for every source of the catalog, fetch (outside any lock),
 * parse strictly, pass the plausibility gate, keep the previous ranges on any failure, then replace the stored ranges
 * atomically and record one state row per source in one write unit. Events after the write.
 */
final readonly class CatalogSync
{
    /**
     * @param bool $outboundEnabled false = air-gapped: nothing is fetched (env-only)
     * @param int $keepStates state rows kept per source
     */
    public function __construct(
        private CatalogDataInterface $data,
        private RangesStoreInterface $store,
        private RangesFetcherInterface $fetcher,
        private CatalogStateStoreInterface $states,
        private RangesParser $parser,
        private PlausibilityGate $gate,
        private EventDispatcherInterface $events,
        private ClockInterface $clock,
        private LoggerInterface $logger = new NullLogger(),
        private bool $outboundEnabled = true,
        private int $keepStates = 50,
    ) {
    }

    /**
     * Fetches every source (or one).
     *
     * @throws CatalogException `CATALOG_UNKNOWN_SOURCE` when `$onlyUrl` is not a source of the catalog
     */
    public function sync(?string $onlyUrl = null, bool $dryRun = false): SyncReport
    {
        $now      = $this->clock->now();
        $sources  = $this->sources($onlyUrl);
        $accepted = $this->store->load();
        $states   = [];
        $updated  = [];
        $failed   = [];
        foreach ($sources as $source) {
            if (!$source->isSupported() || !$this->outboundEnabled) {
                $states[] = new CatalogState($source->url, $this->data->version(), $now, CatalogState::SKIPPED, null, 0, $source->isSupported() ? 'OUTBOUND_DISABLED' : 'FORMAT_NOT_SUPPORTED');

                continue;
            }
            try {
                $body = $this->fetcher->fetch($source->url);
            } catch (CatalogException $exception) {
                $states[] = $this->failure($source, $exception, $now);
                $failed[] = $source->url;

                continue;
            }
            $state    = $this->accept($source, $body, $accepted, $now, false, false);
            $states[] = $state;
            if ($state->status === CatalogState::OK) {
                $updated[] = $source->url;
            } elseif ($state->status === CatalogState::FAILED) {
                $failed[] = $source->url;
            }
        }

        return $this->finish($accepted, $states, $updated, $failed, $dryRun);
    }

    /**
     * Imports a ranges file for one source by hand (air-gapped hosts, contract section 17.3), through the same parser
     * and plausibility gate.
     *
     * With `$acceptChange` the change-ratio checks against the accepted ranges are skipped (a confirmed vendor
     * expansion); parsing, the empty check and the /8 or /16 floor still apply.
     *
     * @throws CatalogException `CATALOG_UNKNOWN_SOURCE` or `FORMAT_NOT_SUPPORTED`
     */
    public function import(string $url, string $body, bool $dryRun = false, bool $acceptChange = false): SyncReport
    {
        $source = $this->sources($url)[0];
        if (!$source->isSupported()) {
            throw new CatalogException('FORMAT_NOT_SUPPORTED', 'This source format cannot be imported by this version.');
        }
        $accepted = $this->store->load();
        $state    = $this->accept($source, $body, $accepted, $this->clock->now(), true, $acceptChange);
        $ok       = $state->status === CatalogState::OK;

        return $this->finish($accepted, [$state], $ok ? [$url] : [], $state->status === CatalogState::FAILED ? [$url] : [], $dryRun);
    }

    /**
     * The snapshot version for a data version and accepted ranges.
     *
     * @param array<string, SourceRanges> $accepted
     */
    public static function version(string $dataVersion, array $accepted): string
    {
        ksort($accepted);

        return $dataVersion . '+' . substr(hash('sha256', implode("\n", array_map(static fn (SourceRanges $ranges): string => $ranges->source->url . ' ' . $ranges->contentHash, $accepted))), 0, 12);
    }

    /**
     * Parses and gates one body; on success replaces the accepted ranges of the source.
     *
     * @param array<string, SourceRanges> $accepted updated in place
     * @param bool $manual an operator import (no first-feed size cap)
     * @param bool $acceptChange an operator import skipping the change-ratio checks
     */
    private function accept(RangeSource $source, string $body, array &$accepted, DateTimeImmutable $now, bool $manual, bool $acceptChange): CatalogState
    {
        $previous = $accepted[$source->url] ?? null;
        try {
            $ranges = $this->parser->parse($body, $source->format, $this->tokensOf($source->url));
            $hash   = self::hashOf($ranges);
            if ($previous !== null && $previous->contentHash === $hash) {
                $accepted[$source->url] = new SourceRanges($source, $previous->ranges, $now, $hash);

                return new CatalogState($source->url, $this->data->version(), $now, CatalogState::UNCHANGED, $hash, $ranges->count());
            }
            $this->gate->check($ranges, $previous?->ranges, $manual, $acceptChange);
        } catch (CatalogException $exception) {
            return $this->failure($source, $exception, $now);
        }
        $accepted[$source->url] = new SourceRanges($source, $ranges, $now, $hash);

        return new CatalogState($source->url, $this->data->version(), $now, CatalogState::OK, $hash, $ranges->count());
    }

    /**
     * Stores the outcome (unless dry run) and dispatches the events.
     *
     * @param array<string, SourceRanges> $accepted
     * @param list<CatalogState> $states
     * @param list<string> $updated
     * @param list<string> $failed
     */
    private function finish(array $accepted, array $states, array $updated, array $failed, bool $dryRun): SyncReport
    {
        if ($dryRun) {
            return new SyncReport(self::version($this->data->version(), $accepted), $states, true);
        }
        $accepted = self::withStoredRdns($accepted, $this->store);
        $version  = self::version($this->data->version(), $accepted);
        $this->store->save($accepted);
        $this->states->record($states);
        $this->states->trim($this->keepStates);
        foreach ($states as $state) {
            if ($state->status === CatalogState::FAILED) {
                $this->events->dispatch(new AiCatalogSyncFailed($state->sourceUrl, (string) $state->errorCode));
            }
        }
        $this->events->dispatch(new AiCatalogUpdated($version, $updated, $failed));

        return new SyncReport($version, $states, false);
    }

    /**
     * The state of a failed source (logged with its code, never the fetched content).
     */
    private function failure(RangeSource $source, CatalogException $exception, DateTimeImmutable $now): CatalogState
    {
        $this->logger->warning('AI guard catalog source refused; previous ranges kept.', ['source' => $source->url, 'code' => $exception->errorCode()]);

        return new CatalogState($source->url, $this->data->version(), $now, CatalogState::FAILED, null, 0, $exception->errorCode());
    }

    /**
     * The accepted ranges with the reverse-DNS sources (0.2.1) as they are stored now: the verify run may have
     * written them while the feeds were fetched, so they are read again just before the save instead of being
     * written back from the copy loaded at the start. An unreadable store keeps the loaded copy.
     *
     * @param array<string, SourceRanges> $accepted
     *
     * @return array<string, SourceRanges>
     */
    public static function withStoredRdns(array $accepted, RangesStoreInterface $store): array
    {
        try {
            $stored = $store->load();
        } catch (CatalogException) {
            return $accepted;
        }
        foreach ($accepted as $url => $ranges) {
            if ($ranges->source->rdnsEntry() !== null) {
                unset($accepted[$url]);
            }
        }
        foreach ($stored as $url => $ranges) {
            if ($ranges->source->rdnsEntry() !== null) {
                $accepted[$url] = $ranges;
            }
        }

        return $accepted;
    }

    /**
     * The User-Agent tokens of the entries using a source (the service names a SAIL document is read for).
     *
     * @return list<string>
     */
    private function tokensOf(string $url): array
    {
        $tokens = [];
        foreach ($this->data->entries() as $entry) {
            foreach ($entry->rangeSources as $source) {
                if ($source->url === $url) {
                    foreach ($entry->uaTokens as $token) {
                        $tokens[] = $token;
                    }
                }
            }
        }

        return $tokens;
    }

    /**
     * The distinct sources of the catalog, or the one asked for.
     *
     * @throws CatalogException `CATALOG_UNKNOWN_SOURCE`
     *
     * @return list<RangeSource>
     */
    private function sources(?string $onlyUrl): array
    {
        $sources = [];
        foreach ($this->data->entries() as $entry) {
            foreach ($entry->rangeSources as $source) {
                if ($onlyUrl === null || $source->url === $onlyUrl) {
                    $sources[$source->url] ??= $source;
                }
            }
        }
        if ($sources === []) {
            throw new CatalogException('CATALOG_UNKNOWN_SOURCE', 'The URL is not a ranges source of the catalog.');
        }

        return array_values($sources);
    }

    /**
     * Content hash of a set of networks (order-independent).
     */
    private static function hashOf(IpRangeSet $ranges): string
    {
        $networks = array_map(static fn (Cidr $network): string => (string) $network, $ranges->networks());
        sort($networks);

        return hash('sha256', implode("\n", $networks));
    }
}
