<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Infrastructure\Symfony\Command;

use Nowo\AiGuardBundle\Application\GuardOutcome;
use Nowo\AiGuardBundle\Application\GuardRequest;
use Nowo\AiGuardBundle\Domain\Model\RequestFacts;
use Nowo\AiGuardBundle\Infrastructure\Symfony\Http\RequestFactsFactory;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

use function implode;
use function is_string;

/**
 * `nowo:ai-guard:classify`: shows the verdict and the decision a request would get (no event, nothing stored), for
 * tuning rules before switching a zone to `enforce`.
 */
#[AsCommand(name: 'nowo:ai-guard:classify', description: 'Shows how the AI guard would classify and decide a request.')]
final class ClassifyCommand extends Command
{
    /**
     * Creates the classify command.
     */
    public function __construct(private readonly GuardRequest $guard)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('ua', null, InputOption::VALUE_REQUIRED, 'User-Agent', '')
            ->addOption('ip', null, InputOption::VALUE_REQUIRED, 'Client IP address', '')
            ->addOption('path', null, InputOption::VALUE_REQUIRED, 'Path', '/')
            ->addOption('host', null, InputOption::VALUE_REQUIRED, 'Host', 'localhost')
            ->addOption('method', null, InputOption::VALUE_REQUIRED, 'HTTP method', 'GET')
            ->addOption('route', null, InputOption::VALUE_REQUIRED, 'Route name');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io    = new SymfonyStyle($input, $output);
        $route = $input->getOption('route');
        $facts = new RequestFacts(
            self::option($input, 'method'),
            'https',
            self::option($input, 'host'),
            RequestFactsFactory::path(self::option($input, 'path')),
            RequestFactsFactory::clientIp(self::option($input, 'ip')),
            self::option($input, 'ua'),
            [],
            is_string($route) ? $route : null,
        );
        $outcome = $this->guard->guard($facts, true);
        if (!$outcome instanceof GuardOutcome) {
            $io->writeln('Not classified (mode off, exempt path or zone off).');

            return CommandExit::OK;
        }
        $decision = $outcome->decision;
        $verdict  = $decision->verdict;
        $io->definitionList(
            ['Zone' => $decision->zone->value . ' (' . $decision->mode->value . ')'],
            ['Class' => $verdict->class->value],
            ['Entry' => $verdict->entryId ?? '-'],
            ['Purpose' => $verdict->purpose->value],
            ['Confidence' => $verdict->confidence->band->value . ' (' . $verdict->confidence->score . ')'],
            ['Evidence' => implode(', ', $verdict->evidence)],
            ['Action' => $decision->action->value],
            ['Would' => $decision->wouldAction->value],
            ['Reason' => $decision->reason->value . ' ' . $decision->ruleRef],
            ['Catalog' => $verdict->catalogVersion],
        );

        return CommandExit::OK;
    }

    /**
     * A string option.
     */
    private static function option(InputInterface $input, string $name): string
    {
        $value = $input->getOption($name);

        return is_string($value) ? $value : '';
    }
}
