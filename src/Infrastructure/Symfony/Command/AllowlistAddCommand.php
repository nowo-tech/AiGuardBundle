<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Infrastructure\Symfony\Command;

use Nowo\AiGuardBundle\Application\Policy\AllowlistManager;
use Nowo\AiGuardBundle\Domain\Allow\AllowEntryKind;
use Nowo\AiGuardBundle\Domain\Exception\InvalidValueException;
use Nowo\AiGuardBundle\Domain\Model\TenantRef;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

use function is_numeric;
use function is_string;
use function sprintf;

/**
 * `nowo:ai-guard:allowlist:add <kind> <value> --reason=… [--days=30] [--zone=…] [--tenant=…]`: creates a database
 * allow entry with the same validator as the admin form (a prefix is given as an address and stored as its key). The
 * actor is `cli:<os user>`.
 */
#[AsCommand(name: 'nowo:ai-guard:allowlist:add', description: 'Creates an AI guard database allow entry.')]
final class AllowlistAddCommand extends Command
{
    /**
     * Creates the command.
     */
    public function __construct(private readonly AllowlistManager $allowlist)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('kind', InputArgument::REQUIRED, 'prefix (give an address), operator (catalog id) or cidr.')
            ->addArgument('value', InputArgument::REQUIRED, 'The address, operator id or network.')
            ->addOption('reason', null, InputOption::VALUE_REQUIRED, 'Why (required, one line, at most 255 characters).')
            ->addOption('days', null, InputOption::VALUE_REQUIRED, 'Days until it expires (1..allowlist.max_days).', '30')
            ->addOption('zone', null, InputOption::VALUE_REQUIRED, 'One zone (default: every zone).')
            ->addOption('tenant', null, InputOption::VALUE_REQUIRED, 'One tenant (default: the whole instance).');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io     = new SymfonyStyle($input, $output);
        $kind   = $input->getArgument('kind');
        $value  = $input->getArgument('value');
        $kind   = is_string($kind) ? AllowEntryKind::tryFrom($kind) : null;
        $days   = $input->getOption('days');
        $reason = $input->getOption('reason');
        $zone   = $input->getOption('zone');
        $tenant = $input->getOption('tenant');
        if (!$kind instanceof AllowEntryKind || !is_string($value) || !is_numeric($days) || !is_string($reason)) {
            $io->error('Give a kind (prefix, operator or cidr), a value, --reason and a numeric --days.');

            return CommandExit::INVALID;
        }
        try {
            $tenantRef = is_string($tenant) ? new TenantRef($tenant) : null;
        } catch (InvalidValueException) {
            $io->error('--tenant is not a tenant reference.');

            return CommandExit::INVALID;
        }
        try {
            $entry = $this->allowlist->create($kind, $value, is_string($zone) ? $zone : null, $tenantRef, $reason, (int) $days, CliActor::current());
        } catch (Throwable $error) {
            return CommandExit::fail($io, $error);
        }
        $io->success(sprintf('Created allow entry %s, expires %s UTC.', $entry->id, $entry->expiresAt->format('Y-m-d H:i')));

        return CommandExit::OK;
    }
}
