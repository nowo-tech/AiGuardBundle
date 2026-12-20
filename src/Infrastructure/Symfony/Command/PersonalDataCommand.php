<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Infrastructure\Symfony\Command;

use Nowo\AiGuardBundle\Domain\Exception\InvalidValueException;
use Nowo\AiGuardBundle\Domain\Model\TenantRef;
use Nowo\AiGuardBundle\Domain\PersonalData\PersonalDataSubject;
use Nowo\AiGuardBundle\Domain\Port\AiGuardPersonalDataInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

use function in_array;
use function is_string;
use function json_encode;
use function sprintf;

use const JSON_PRETTY_PRINT;
use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

/**
 * `nowo:ai-guard:personal-data {count|export|erase} --contact=<e-mail> | --tenant=<ref>` (0.2 S4, design section 8):
 * what the bundle holds about an appellant (by the contact e-mail they gave) or a tenant, its export as JSON, or its
 * erasure. The same operations as {@see AiGuardPersonalDataInterface}, for hosts without their own data subject
 * request flow.
 */
#[AsCommand(name: 'nowo:ai-guard:personal-data', description: 'Counts, exports or erases what the AI guard holds about an appellant or a tenant.')]
final class PersonalDataCommand extends Command
{
    /** The operations. */
    private const OPERATIONS = ['count', 'export', 'erase'];

    /**
     * Creates the command.
     */
    public function __construct(private readonly AiGuardPersonalDataInterface $personalData)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('operation', InputArgument::REQUIRED, 'count, export or erase.')
            ->addOption('contact', null, InputOption::VALUE_REQUIRED, 'The contact e-mail an appellant gave.')
            ->addOption('tenant', null, InputOption::VALUE_REQUIRED, 'The tenant reference.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io        = new SymfonyStyle($input, $output);
        $operation = $input->getArgument('operation');
        $contact   = $input->getOption('contact');
        $tenant    = $input->getOption('tenant');
        if (!in_array($operation, self::OPERATIONS, true)) {
            $io->error('The operation is count, export or erase.');

            return CommandExit::INVALID;
        }
        if (is_string($contact) === is_string($tenant)) {
            $io->error('Give either --contact or --tenant.');

            return CommandExit::INVALID;
        }
        try {
            $subject = is_string($contact) ? PersonalDataSubject::contact($contact) : PersonalDataSubject::tenant(new TenantRef($tenant));
        } catch (InvalidValueException $error) {
            $io->error($error->getMessage());

            return CommandExit::INVALID;
        }
        try {
            $report = match ($operation) {
                'count'  => $this->personalData->count($subject),
                'export' => $this->personalData->export($subject),
                default  => $this->personalData->erase($subject),
            };
        } catch (Throwable $error) {
            return CommandExit::fail($io, $error);
        }
        if ($operation === 'export') {
            $output->writeln(json_encode(['counts' => $report->counts, 'records' => $report->records], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

            return CommandExit::OK;
        }
        $rows = [];
        foreach ($report->counts as $table => $count) {
            $rows[] = [$table, (string) $count];
        }
        $io->table(['Table', $operation === 'erase' ? 'Erased' : 'Rows'], $rows);
        $io->success(sprintf($operation === 'erase' ? 'Erased %d rows.' : 'Found %d rows.', $report->total()));

        return CommandExit::OK;
    }
}
