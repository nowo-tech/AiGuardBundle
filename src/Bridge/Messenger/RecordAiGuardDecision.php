<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Bridge\Messenger;

/**
 * Messenger message of one decision (`decisions.transport: messenger`): scalars only (the record's array form), so
 * any serializer and transport carry it.
 */
final readonly class RecordAiGuardDecision
{
    /**
     * @param array<string, mixed> $record
     */
    public function __construct(public array $record)
    {
    }
}
