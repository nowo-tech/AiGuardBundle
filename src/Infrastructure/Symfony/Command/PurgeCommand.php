<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Infrastructure\Symfony\Command;

use Nowo\AiGuardBundle\Application\Purger;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

use function implode;
use function sprintf;

/**
 * `nowo:ai-guard:purge`: deletes decision rows, aggregates and catalog states past retention (schedule it daily).
 */
#[AsCommand(name: 'nowo:ai-guard:purge', description: 'Deletes AI guard decisions and aggregates past their retention.')]
final class PurgeCommand extends Command
{
    /**
     * Creates the purge command.
     */
    public function __construct(private readonly Purger $purger)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        try {
            $counts = $this->purger->purge();
        } catch (Throwable $error) {
            return CommandExit::fail($io, $error);
        }
        $io->writeln(sprintf('Deleted %d decisions, %d aggregate rows, %d catalog states, %d allow entries, %d appeals; closed %d unanswered appeals.', $counts['decisions'], $counts['aggregates'], $counts['catalog_states'], $counts['allow_entries'], $counts['appeals'], $counts['appeals_expired']));
        if ($counts['rdns_candidates'] + $counts['rdns_negatives'] > 0) {
            $io->writeln(sprintf('Deleted %d reverse-DNS candidates and %d expired reverse-DNS negatives.', $counts['rdns_candidates'], $counts['rdns_negatives']));
        }
        if ($counts['skipped'] !== []) {
            $io->error(sprintf('[RETENTION_UNUSABLE] Nothing was deleted for %s: the value is invalid or cannot be read. Fix the setting and run the purge again.', implode(', ', $counts['skipped'])));

            return CommandExit::FAILURE;
        }

        return CommandExit::OK;
    }
}
