<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Tests\Fixtures\Host;

use Nowo\AiGuardBundle\Domain\Model\RequestFacts;
use Nowo\AiGuardBundle\Domain\Model\Signal;
use Nowo\AiGuardBundle\Domain\Model\SignalKind;
use Nowo\AiGuardBundle\Domain\Port\DetectorInterface;
use Nowo\AiGuardBundle\Infrastructure\Symfony\Attribute\AsAiGuardDetector;

use function str_contains;

/**
 * A host detector: `HeadlessChrome` in the User-Agent is strong evidence.
 */
#[AsAiGuardDetector(priority: 5)]
final readonly class HeadlessDetector implements DetectorInterface
{
    public function detect(RequestFacts $facts): array
    {
        return str_contains($facts->userAgent, 'HeadlessChrome') ? [new Signal('host_headless', SignalKind::Evidence, 'HEADLESS_UA', null, 3.0)] : [];
    }
}
