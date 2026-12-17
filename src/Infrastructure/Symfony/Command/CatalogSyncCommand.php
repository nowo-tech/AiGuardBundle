<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Infrastructure\Symfony\Command;

use Nowo\AiGuardBundle\Application\Catalog\CatalogSync;
use Nowo\AiGuardBundle\Application\Catalog\SyncReport;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

use function is_string;

/**
 * `nowo:ai-guard:catalog:sync`: fetches the vendor ranges (schedule it daily, with jitter). A refused or unreachable
 * source keeps its previous ranges and makes the command exit 1.
 */
#[AsCommand(name: 'nowo:ai-guard:catalog:sync', description: 'Fetches the AI crawler IP ranges published by their operators.')]
final class CatalogSyncCommand extends Command
{
    /**
     * Creates the catalog sync command.
     */
    public function __construct(private readonly CatalogSync $sync)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('source', null, InputOption::VALUE_REQUIRED, 'Only this ranges URL')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Fetch and check, store nothing');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io     = new SymfonyStyle($input, $output);
        $source = $input->getOption('source');
        try {
            $report = $this->sync->sync(is_string($source) ? $source : null, (bool) $input->getOption('dry-run'));
        } catch (Throwable $error) {
            return CommandExit::fail($io, $error);
        }

        return self::print($io, $report);
    }

    /**
     * Prints a report; returns 1 when a source failed.
     */
    public static function print(SymfonyStyle $io, SyncReport $report): int
    {
        $rows = [];
        foreach ($report->states as $state) {
            $rows[] = [$state->sourceUrl, $state->status, $state->prefixCount, $state->errorCode ?? ''];
        }
        $io->table(['Source', 'Status', 'Networks', 'Error'], $rows);
        $io->writeln(($report->dryRun ? 'Dry run, nothing stored. Version would be ' : 'Catalog version ') . $report->version);

        return $report->hasFailures() ? CommandExit::FAILURE : CommandExit::OK;
    }
}
