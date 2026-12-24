<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Infrastructure\Symfony\Command;

use Nowo\AiGuardBundle\Application\Catalog\CatalogStatus;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

use function implode;

/**
 * `nowo:ai-guard:catalog:status`: age and last outcome of every ranges source; exits 1 when `degraded`.
 */
#[AsCommand(name: 'nowo:ai-guard:catalog:status', description: 'Shows the age and the last sync outcome of every AI crawler ranges source.')]
final class CatalogStatusCommand extends Command
{
    /**
     * Creates the catalog status command.
     */
    public function __construct(private readonly CatalogStatus $status)
    {
        parent::__construct();
    }

    /** What each shared store state means and what to do. */
    private const SHARED_HINTS = [
        CatalogStatus::SHARED_PARTIAL        => 'Shared ranges: partial (a supported source has no ranges; those vendors stay declared_bot). Run a full nowo:ai-guard:catalog:sync once their feeds answer.',
        CatalogStatus::SHARED_EMPTY          => 'Shared ranges: the generation marker is missing and nothing is stored (never synced, or the cache pool was flushed, evicted or expired): run a full nowo:ai-guard:catalog:sync.',
        CatalogStatus::SHARED_MARKER_MISSING => 'Shared ranges: the generation marker is missing while the data is stored (evicted): run a full nowo:ai-guard:catalog:sync.',
        CatalogStatus::SHARED_LOST           => 'Shared ranges: the data is missing while its generation marker remains (evicted), or the cache pool is down: pods keep their last good copy; run a full nowo:ai-guard:catalog:sync.',
        CatalogStatus::SHARED_REFUSED        => 'Shared ranges: the stored value is refused (signature, size or implausible networks): pods keep their last good copy; check catalog.cache_secret and run a full nowo:ai-guard:catalog:sync.',
        CatalogStatus::SHARED_SECRET_INVALID => 'Shared ranges: catalog.cache_secret (default kernel.secret) is shorter than 16 bytes: no pod can read or write the ranges; set a longer secret.',
    ];

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        try {
            $sources = $this->status->sources();
        } catch (Throwable $error) {
            return CommandExit::fail($io, $error);
        }
        $rows = [];
        foreach ($sources as $source) {
            $rows[] = [
                $source->url,
                implode(', ', $source->entries),
                $source->acceptedAt?->format('Y-m-d H:i') ?? '-',
                $source->networks,
                $source->lastState->status ?? '-',
                $source->lastState->errorCode ?? '',
                $source->stale ? 'stale' : '',
            ];
        }
        $io->table(['Source', 'Entries', 'Accepted', 'Networks', 'Last sync', 'Error', ''], $rows);
        $overall = CatalogStatus::overall($sources);
        $shared  = $this->status->sharedState();
        if ($shared !== null && $shared !== CatalogStatus::SHARED_OK) {
            // 0.3 (Q-K8S-4, ZPP-9, ZPP-10): a probe or an alert reads the exit code and triggers a full sync.
            $overall = $shared === CatalogStatus::SHARED_PARTIAL ? 'partial' : 'degraded';
            $io->warning(self::SHARED_HINTS[$shared]);
        }
        $io->writeln('Catalog data ' . $this->status->dataVersion() . ': ' . $overall);

        return $overall === 'ok' ? CommandExit::OK : CommandExit::FAILURE;
    }
}
