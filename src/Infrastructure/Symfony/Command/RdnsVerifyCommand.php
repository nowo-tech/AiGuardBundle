<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Infrastructure\Symfony\Command;

use Nowo\AiGuardBundle\Application\Rdns\RdnsVerifier;
use Nowo\AiGuardBundle\Domain\Rdns\RdnsReport;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

use function sprintf;

/**
 * `nowo:ai-guard:rdns:verify` (0.2.1, `rdns.enabled`): checks the pending reverse-DNS candidates within the lookup and
 * time budgets (also run by `nowo:ai-guard:catalog:sync`). Prints counts only, never an address.
 */
#[AsCommand(name: 'nowo:ai-guard:rdns:verify', description: 'Verifies pending AI crawler claims by reverse and forward DNS.')]
final class RdnsVerifyCommand extends Command
{
    /**
     * Creates the command.
     */
    public function __construct(private readonly RdnsVerifier $verifier)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        try {
            self::print($io, $this->verifier->run());
        } catch (Throwable $error) {
            return CommandExit::fail($io, $error);
        }

        return CommandExit::OK;
    }

    /**
     * Prints a report.
     */
    public static function print(SymfonyStyle $io, RdnsReport $report): void
    {
        $io->writeln(sprintf(
            'Reverse DNS: %d checked, %d verified, %d rejected, %d skipped, %d expired, %d lookups%s.',
            $report->checked,
            $report->verified,
            $report->rejected,
            $report->skipped,
            $report->expired,
            $report->lookups,
            $report->exhausted ? '; budget reached, the rest waits for the next run' : '',
        ));
    }
}
