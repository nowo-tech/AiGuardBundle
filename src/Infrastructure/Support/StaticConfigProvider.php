<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Infrastructure\Support;

use Nowo\AiGuardBundle\Domain\Model\AiGuardSettings;
use Nowo\AiGuardBundle\Domain\Port\AiGuardConfigProviderInterface;

/**
 * The default settings provider: the values of the bundle configuration (environment), fixed for the process.
 */
final readonly class StaticConfigProvider implements AiGuardConfigProviderInterface
{
    /**
     * Creates the static config provider.
     */
    public function __construct(private AiGuardSettings $settings)
    {
    }

    /**
     * {@inheritDoc}
     */
    public function settings(): AiGuardSettings
    {
        return $this->settings;
    }
}
