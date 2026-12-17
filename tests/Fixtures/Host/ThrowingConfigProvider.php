<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Tests\Fixtures\Host;

use Nowo\AiGuardBundle\Domain\Model\AiGuardSettings;
use Nowo\AiGuardBundle\Domain\Port\AiGuardConfigProviderInterface;
use RuntimeException;

/**
 * A settings provider whose backing store is down.
 */
final readonly class ThrowingConfigProvider implements AiGuardConfigProviderInterface
{
    public function settings(): AiGuardSettings
    {
        throw new RuntimeException('settings store down');
    }
}
