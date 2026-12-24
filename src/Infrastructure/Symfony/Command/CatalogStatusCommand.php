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
        if ($this->status->sharedMarkerMissing()) {
            // 0.3 (Q-K8S-4): a flushed or expired shared pool; a CronJob or an alert can trigger a full sync on it.
            $overall = 'degraded';
            $io->warning('The shared ranges generation marker is missing (never synced, or the cache pool flushed, evicted or expired it): run a full nowo:ai-guard:catalog:sync.');
        }
        $io->writeln('Catalog data ' . $this->status->dataVersion() . ': ' . $overall);

        return $overall === 'ok' ? CommandExit::OK : CommandExit::FAILURE;
    }
}
