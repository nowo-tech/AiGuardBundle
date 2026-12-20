<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Infrastructure\Symfony\Command;

use Nowo\AiGuardBundle\Application\Policy\AllowlistManager;
use Nowo\AiGuardBundle\Domain\Allow\AllowEntry;
use Nowo\AiGuardBundle\Domain\Port\AllowEntriesStoreInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

use function is_string;
use function sprintf;

/**
 * `nowo:ai-guard:allowlist:revoke <id>`: revokes a database allow entry (actor `cli:<os user>`).
 */
#[AsCommand(name: 'nowo:ai-guard:allowlist:revoke', description: 'Revokes an AI guard database allow entry.')]
final class AllowlistRevokeCommand extends Command
{
    /**
     * Creates the command.
     */
    public function __construct(private readonly AllowlistManager $allowlist, private readonly AllowEntriesStoreInterface $store)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('id', InputArgument::REQUIRED, 'The entry id.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io    = new SymfonyStyle($input, $output);
        $id    = $input->getArgument('id');
        $entry = is_string($id) ? $this->store->find($id) : null;
        if (!$entry instanceof AllowEntry) {
            $io->error('No allow entry with this id.');

            return CommandExit::INVALID;
        }
        try {
            $this->allowlist->revoke($entry->id, $entry->version, CliActor::current());
        } catch (Throwable $error) {
            return CommandExit::fail($io, $error);
        }
        $io->success(sprintf('Revoked allow entry %s.', $entry->id));

        return CommandExit::OK;
    }
}
