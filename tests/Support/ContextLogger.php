<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Tests\Support;

use Psr\Log\AbstractLogger;
use Stringable;

use function implode;
use function is_string;
use function json_encode;

use const JSON_THROW_ON_ERROR;

/**
 * Keeps the level and `message + JSON context` of every record (to assert what a log line never carries).
 */
final class ContextLogger extends AbstractLogger
{
    /** @var list<string> */
    public array $levels = [];

    /** @var list<string> */
    public array $lines = [];

    public function log(mixed $level, string|Stringable $message, array $context = []): void
    {
        $this->levels[] = is_string($level) ? $level : 'log';
        $this->lines[]  = $message . ' ' . json_encode($context, JSON_THROW_ON_ERROR);
    }

    public function dump(): string
    {
        return implode("\n", $this->lines);
    }
}
