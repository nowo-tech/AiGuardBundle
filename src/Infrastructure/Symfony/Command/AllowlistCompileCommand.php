<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Infrastructure\Symfony\Command;

use Nowo\AiGuardBundle\Domain\Port\AllowSnapshotWriterInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

use function sprintf;

/**
 * `nowo:ai-guard:allowlist:compile`: writes this node's allowlist snapshot from the database (Q-AG2-3). Schedule it
 * every minute on every node: it brings entries changed on another node and drops expired ones. Safe to run
 * concurrently.
 */
#[AsCommand(name: 'nowo:ai-guard:allowlist:compile', description: 'Compiles the AI guard database allow entries into this node\'s snapshot.')]
final class AllowlistCompileCommand extends Command
{
    /**
     * Creates the command.
     */
    public function __construct(private readonly AllowSnapshotWriterInterface $snapshot)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        try {
            $count = $this->snapshot->compile();
        } catch (Throwable $error) {
            return CommandExit::fail($io, $error);
        }
        $io->writeln(sprintf('Compiled %d allow entries in force.', $count));

        return CommandExit::OK;
    }
}
