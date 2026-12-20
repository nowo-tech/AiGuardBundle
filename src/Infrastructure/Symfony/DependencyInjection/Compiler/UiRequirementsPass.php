<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Infrastructure\Symfony\DependencyInjection\Compiler;

use Nowo\AiGuardBundle\Infrastructure\Symfony\Controller\AdminController;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Exception\InvalidArgumentException;

use function sprintf;

/**
 * Fails the build when the admin pages are on (`ui.enabled`) and a framework service they need is missing: forms,
 * the translator and CSRF protection (the pages' change forms post CSRF tokens).
 */
final class UiRequirementsPass implements CompilerPassInterface
{
    /** Services the admin pages need, with what enables them. */
    private const REQUIRED = [
        'form.factory'                => 'symfony/form (framework.form)',
        'translator'                  => 'symfony/translation (framework.translator)',
        'security.csrf.token_manager' => 'symfony/security-csrf (framework.csrf_protection)',
    ];

    /**
     * {@inheritDoc}
     */
    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasDefinition(AdminController::class)) {
            return;
        }
        foreach (self::REQUIRED as $id => $package) {
            if (!$container->has($id)) {
                throw new InvalidArgumentException(sprintf('nowo_ai_guard.ui.enabled: the admin pages need %s; enable it, or set ui.enabled: false.', $package));
            }
        }
    }
}
