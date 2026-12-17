<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Infrastructure\Symfony\Command;

use Nowo\AiGuardBundle\Application\Catalog\CatalogSync;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

use function file_get_contents;
use function filesize;
use function is_file;
use function is_string;

/**
 * `nowo:ai-guard:catalog:import <source-url> <file>`: imports a ranges file by hand (air-gapped hosts), through the
 * same parser and plausibility gate as the sync; `--accept-change` skips only the change-ratio checks.
 */
#[AsCommand(name: 'nowo:ai-guard:catalog:import', description: 'Imports a downloaded AI crawler ranges file for one catalog source.')]
final class CatalogImportCommand extends Command
{
    /**
     * Creates the catalog import command.
     */
    public function __construct(private readonly CatalogSync $sync, private readonly int $maxBytes = 1_048_576)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('source', InputArgument::REQUIRED, 'The ranges URL of the catalog the file belongs to')
            ->addArgument('file', InputArgument::REQUIRED, 'The downloaded ranges file')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Check, store nothing')
            ->addOption('accept-change', null, InputOption::VALUE_NONE, 'Accept a change of network count or address space beyond max_change_ratio (a checked vendor expansion); every other check still applies');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io     = new SymfonyStyle($input, $output);
        $source = $input->getArgument('source');
        $file   = $input->getArgument('file');
        $size   = is_string($file) && is_file($file) ? filesize($file) : false;
        $body   = $size !== false && $size <= $this->maxBytes ? file_get_contents((string) $file) : false;
        if (!is_string($source) || !is_string($body)) {
            $io->error('The file cannot be read or is larger than catalog.max_bytes.');

            return CommandExit::INVALID;
        }
        try {
            $report = $this->sync->import($source, $body, (bool) $input->getOption('dry-run'), (bool) $input->getOption('accept-change'));
        } catch (Throwable $error) {
            return CommandExit::fail($io, $error);
        }

        return CatalogSyncCommand::print($io, $report);
    }
}
