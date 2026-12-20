<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Infrastructure\Symfony\Command;

use Nowo\AiGuardBundle\Domain\Allow\AllowEntry;
use Nowo\AiGuardBundle\Domain\Allow\AllowEntryFilter;
use Nowo\AiGuardBundle\Domain\Allow\AllowEntryKind;
use Nowo\AiGuardBundle\Domain\Allow\AllowEntryStatus;
use Nowo\AiGuardBundle\Domain\Decision\DecisionCursor;
use Nowo\AiGuardBundle\Domain\Port\AllowEntriesStoreInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

use function is_string;
use function substr;

/**
 * `nowo:ai-guard:allowlist:list [--status=active|expired|revoked] [--kind=prefix|operator|cidr]`: the database allow
 * entries, newest first. Prefix entries show the first 8 hex characters of their key only.
 */
#[AsCommand(name: 'nowo:ai-guard:allowlist:list', description: 'Lists the AI guard database allow entries.')]
final class AllowlistListCommand extends Command
{
    /** Rows read per page. */
    private const PAGE = 200;

    /**
     * Creates the command.
     */
    public function __construct(private readonly AllowEntriesStoreInterface $store, private readonly ClockInterface $clock)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('status', null, InputOption::VALUE_REQUIRED, 'active, expired or revoked.')
            ->addOption('kind', null, InputOption::VALUE_REQUIRED, 'prefix, operator or cidr.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io     = new SymfonyStyle($input, $output);
        $status = $input->getOption('status');
        $kind   = $input->getOption('kind');
        $status = is_string($status) ? AllowEntryStatus::tryFrom($status) ?? false : null;
        $kind   = is_string($kind) ? AllowEntryKind::tryFrom($kind) ?? false : null;
        if ($status === false || $kind === false) {
            $io->error('--status must be active, expired or revoked; --kind prefix, operator or cidr.');

            return CommandExit::INVALID;
        }
        $now    = $this->clock->now();
        $filter = new AllowEntryFilter($status, $kind);
        $rows   = [];
        $after  = null;
        do {
            $page = $this->store->page($filter, $after, self::PAGE, $now);
            foreach ($page->rows as $entry) {
                $rows[] = [$entry->id, $entry->kind->value, self::shown($entry), $entry->zone ?? '*', $entry->tenant ?? '', $entry->status($now)->value, $entry->expiresAt->format('Y-m-d H:i'), $entry->createdBy];
            }
            $after = $page->next;
        } while ($after instanceof DecisionCursor);
        $io->table(['Id', 'Kind', 'Value', 'Zone', 'Tenant', 'Status', 'Expires (UTC)', 'Created by'], $rows);

        return CommandExit::OK;
    }

    /**
     * The value as shown: 8 hex characters of a prefix key, else the value.
     */
    private static function shown(AllowEntry $entry): string
    {
        return $entry->kind === AllowEntryKind::Prefix ? substr($entry->value, 0, 8) . '…' : $entry->value;
    }
}
