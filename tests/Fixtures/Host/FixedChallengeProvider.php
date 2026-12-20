<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Tests\Fixtures\Host;

use Nowo\AiGuardBundle\Domain\Challenge\ChallengeContext;
use Nowo\AiGuardBundle\Domain\Port\ChallengeProviderInterface;
use RuntimeException;

/**
 * A host challenge provider: accepts the solution "solved"; renders a marker, or throws when asked to (`broken`).
 */
final class FixedChallengeProvider implements ChallengeProviderInterface
{
    public function __construct(private readonly bool $broken = false)
    {
    }

    public function render(ChallengeContext $context): string
    {
        if ($this->broken) {
            throw new RuntimeException('widget down');
        }

        return '<span data-host-widget="' . $context->zone . '" data-nonce="' . $context->nonce . '"></span>';
    }

    public function verify(string $payload): bool
    {
        return $payload === 'solved';
    }
}
