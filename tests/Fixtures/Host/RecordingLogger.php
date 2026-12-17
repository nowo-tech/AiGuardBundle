<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Tests\Fixtures\Host;

use Psr\Log\AbstractLogger;
use Stringable;

use function is_string;

/**
 * Keeps `level: message` lines (no context).
 */
final class RecordingLogger extends AbstractLogger
{
    /** @var list<string> */
    public array $lines = [];

    public function log(mixed $level, string|Stringable $message, array $context = []): void
    {
        $this->lines[] = (is_string($level) ? $level : 'log') . ': ' . $message;
    }
}
