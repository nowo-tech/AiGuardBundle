<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Tests\Support;

use BackedEnum;
use Nowo\AuditKitBundle\ActionLog\AbstractActionLog;
use Nowo\AuditKitBundle\ActionLog\ActionLogRecorderInterface;

/**
 * Action log recorder of the tests: keeps what it was given.
 */
final class RecordingActionLog implements ActionLogRecorderInterface
{
    /** @var list<array{action: string, context: array<string, mixed>, scope: ?string}> */
    public array $records = [];

    public function record(string|BackedEnum $action, ?object $actor = null, ?object $subject = null, array $context = [], ?string $scope = null): AbstractActionLog
    {
        $this->records[] = ['action' => $action instanceof BackedEnum ? (string) $action->value : $action, 'context' => $context, 'scope' => $scope];

        return new class extends AbstractActionLog {
        };
    }

    public function recordAndFlush(string|BackedEnum $action, ?object $actor = null, ?object $subject = null, array $context = [], ?string $scope = null): AbstractActionLog
    {
        return $this->record($action, $actor, $subject, $context, $scope);
    }
}
