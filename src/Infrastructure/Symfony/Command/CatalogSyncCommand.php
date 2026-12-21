<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Infrastructure\Symfony\Command;

use Nowo\AiGuardBundle\Application\Catalog\CatalogSync;
use Nowo\AiGuardBundle\Application\Catalog\SyncReport;
use Nowo\AiGuardBundle\Application\Rdns\RdnsVerifier;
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
 * source keeps its previous ranges and makes the command exit 1. With `rdns.enabled` (0.2.1) it then runs the
 * reverse-DNS check of the pending candidates (skipped with `--source`, `--dry-run` or `--no-rdns`).
 */
#[AsCommand(name: 'nowo:ai-guard:catalog:sync', description: 'Fetches the AI crawler IP ranges published by their operators.')]
final class CatalogSyncCommand extends Command
{
    /**
     * Creates the catalog sync command.
     */
    public function __construct(private readonly CatalogSync $sync, private readonly ?RdnsVerifier $rdns = null)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('source', null, InputOption::VALUE_REQUIRED, 'Only this ranges URL')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Fetch and check, store nothing')
            ->addOption('no-rdns', null, InputOption::VALUE_NONE, 'Skip the reverse-DNS check (rdns.enabled)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io     = new SymfonyStyle($input, $output);
        $source = $input->getOption('source');
        $dryRun = (bool) $input->getOption('dry-run');
        try {
            $report = $this->sync->sync(is_string($source) ? $source : null, $dryRun);
        } catch (Throwable $error) {
            return CommandExit::fail($io, $error);
        }
        $exit = self::print($io, $report);
        if (!$this->rdns instanceof RdnsVerifier || is_string($source) || $dryRun || (bool) $input->getOption('no-rdns')) {
            return $exit;
        }
        try {
            RdnsVerifyCommand::print($io, $this->rdns->run());
        } catch (Throwable $error) {
            return CommandExit::fail($io, $error);
        }

        return $exit;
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
