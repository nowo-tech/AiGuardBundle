<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Infrastructure\Symfony\DependencyInjection\Compiler;

use Nowo\AiGuardBundle\Domain\Policy\PolicySet;
use Nowo\AiGuardBundle\Infrastructure\Symfony\Attribute\AiGuardZone;
use ReflectionClass;
use ReflectionMethod;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Exception\InvalidArgumentException;

use function class_exists;
use function in_array;
use function is_array;
use function is_string;
use function sprintf;

/**
 * Collects `#[AiGuardZone]` from the host's controllers (services tagged `controller.service_arguments`) into the
 * policy's controller map (`Class` or `Class::method` => zone). An unknown zone id fails the build.
 */
final class AiGuardZonePass implements CompilerPassInterface
{
    /** Parameter listing the declared zone ids. */
    public const ZONES_PARAMETER = 'nowo_ai_guard.zone_ids';

    /**
     * {@inheritDoc}
     */
    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasDefinition(PolicySet::class) || !$container->hasParameter(self::ZONES_PARAMETER)) {
            return;
        }
        $zones = $container->getParameter(self::ZONES_PARAMETER);
        $zones = is_array($zones) ? $zones : [];
        $map   = [];
        foreach ($container->findTaggedServiceIds('controller.service_arguments') as $id => $tags) {
            $class = $container->getDefinition($id)->getClass() ?? $id;
            $class = $container->getParameterBag()->resolveValue($class);
            if (!is_string($class) || !class_exists($class)) {
                continue;
            }
            $reflection = new ReflectionClass($class);
            foreach ($reflection->getAttributes(AiGuardZone::class) as $attribute) {
                $map[$class] = self::zone($attribute->newInstance(), $zones, $class);
            }
            foreach ($reflection->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
                foreach ($method->getAttributes(AiGuardZone::class) as $attribute) {
                    $map[$class . '::' . $method->getName()] = self::zone($attribute->newInstance(), $zones, $class . '::' . $method->getName());
                }
            }
        }
        $container->getDefinition(PolicySet::class)->replaceArgument(3, $map);
    }

    /**
     * The zone id of an attribute, checked against the declared zones.
     *
     * @param array<mixed> $zones
     *
     * @throws InvalidArgumentException
     */
    private static function zone(AiGuardZone $attribute, array $zones, string $where): string
    {
        if (!in_array($attribute->zone, $zones, true)) {
            throw new InvalidArgumentException(sprintf('#[AiGuardZone("%s")] on %s names a zone that is not declared under nowo_ai_guard.zones.', $attribute->zone, $where));
        }

        return $attribute->zone;
    }
}
