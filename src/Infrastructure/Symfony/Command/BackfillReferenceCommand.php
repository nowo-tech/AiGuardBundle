<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Infrastructure\Symfony\Command;

use Nowo\AiGuardBundle\Domain\Port\DecisionReferenceBackfillInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

use function is_numeric;
use function max;
use function min;
use function sprintf;

/**
 * `nowo:ai-guard:decisions:backfill-reference`: writes the `reference` column of decision rows stored before 0.2, in
 * chunks (one write unit each). Idempotent: run it again after an interruption; rows written from 0.2 on already have
 * it.
 */
#[AsCommand(name: 'nowo:ai-guard:decisions:backfill-reference', description: 'Fills the reference column of AI guard decisions stored before 0.2.')]
final class BackfillReferenceCommand extends Command
{
    /**
     * Creates the backfill command.
     */
    public function __construct(private readonly DecisionReferenceBackfillInterface $backfill)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('chunk', null, InputOption::VALUE_REQUIRED, 'Rows per write unit (1..10000).', '1000');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io     = new SymfonyStyle($input, $output);
        $option = $input->getOption('chunk');
        if (!is_numeric($option)) {
            $io->error('--chunk must be a number.');

            return CommandExit::INVALID;
        }
        $chunk = max(1, min(10_000, (int) $option));
        try {
            $before = $this->backfill->missingReferences();
            // one chunk per write unit; the walk ends when no row without a reference is left after the last id read
            $after = $this->backfill->backfillReferences($chunk);
            while ($after !== null) {
                $after = $this->backfill->backfillReferences($chunk, $after);
            }
            $left = $this->backfill->missingReferences();
        } catch (Throwable $error) {
            return CommandExit::fail($io, $error);
        }
        $io->writeln(sprintf('Filled the reference of %d decisions; %d left without one.', max(0, $before - $left), $left));

        return CommandExit::OK;
    }
}
