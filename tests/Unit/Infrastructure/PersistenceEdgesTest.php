<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Tests\Unit\Infrastructure;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\MariaDBPlatform;
use Doctrine\DBAL\Platforms\MySQL80Platform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\LoadClassMetadataEventArgs;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\Mapping\Driver\AttributeDriver;
use Doctrine\Persistence\Mapping\RuntimeReflectionService;
use Doctrine\Persistence\ObjectManager;
use InvalidArgumentException;
use Nowo\AiGuardBundle\Domain\Policy\PolicySet;
use Nowo\AiGuardBundle\Infrastructure\Dbal\ConnectionOnlyRegistry;
use Nowo\AiGuardBundle\Infrastructure\Doctrine\Entity\AiGuardAllowEntry;
use Nowo\AiGuardBundle\Infrastructure\Doctrine\Entity\AiGuardAppeal;
use Nowo\AiGuardBundle\Infrastructure\Doctrine\Entity\AiGuardCatalogState;
use Nowo\AiGuardBundle\Infrastructure\Doctrine\Entity\AiGuardDailyStat;
use Nowo\AiGuardBundle\Infrastructure\Doctrine\Entity\AiGuardDecision;
use Nowo\AiGuardBundle\Infrastructure\Doctrine\Entity\AiGuardRdnsCandidate;
use Nowo\AiGuardBundle\Infrastructure\Doctrine\Entity\AiGuardRdnsNegative;
use Nowo\AiGuardBundle\Infrastructure\Doctrine\SchemaMetadataListener;
use Nowo\AiGuardBundle\Infrastructure\Symfony\DependencyInjection\Compiler\AiGuardZonePass;
use Nowo\AiGuardBundle\Tests\Fixtures\Host\PlainController;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionNamedType;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;

use function dirname;

/**
 * Persistence and container edges: the write-unit registry, the read-only entities, the schema listener on each
 * platform, and the zone-attribute pass on unusual containers.
 */
final class PersistenceEdgesTest extends TestCase
{
    #[Test]
    public function theWriteUnitRegistryHoldsOnlyTheConnection(): void
    {
        $connection = $this->createStub(Connection::class);
        $registry   = new ConnectionOnlyRegistry($connection);
        self::assertSame('nowo_ai_guard', $registry->getDefaultConnectionName());
        self::assertSame($connection, $registry->getConnection());
        self::assertSame($connection, $registry->getConnection('other'));
        self::assertSame(['nowo_ai_guard' => $connection], $registry->getConnections());
        self::assertSame(['nowo_ai_guard' => 'nowo_ai_guard'], $registry->getConnectionNames());
        self::assertSame('nowo_ai_guard', $registry->getDefaultManagerName());
        self::assertSame([], $registry->getManagers());
        self::assertSame([], $registry->getManagerNames());
        self::assertNull($registry->getManagerForClass(AiGuardDecision::class));
        foreach ([
            static fn (): ObjectManager => $registry->getManager(),
            static fn (): ObjectManager => $registry->resetManager(),
            static fn (): object => $registry->getRepository(AiGuardDecision::class),
        ] as $call) {
            try {
                $call();
                self::fail('a manager was returned');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('The AI guard write unit has no entity manager.', $exception->getMessage());
            }
        }
    }

    #[Test]
    public function readOnlyEntitiesCarryTheirValues(): void
    {
        foreach ([AiGuardDecision::class, AiGuardDailyStat::class, AiGuardCatalogState::class, AiGuardAllowEntry::class, AiGuardAppeal::class, AiGuardRdnsCandidate::class, AiGuardRdnsNegative::class] as $class) {
            $reflection = new ReflectionClass($class);
            $arguments  = [];
            foreach ($reflection->getConstructor()?->getParameters() ?? [] as $parameter) {
                $type        = $parameter->getType();
                $name        = $type instanceof ReflectionNamedType ? $type->getName() : 'string';
                $arguments[] = match ($name) {
                    DateTimeImmutable::class => new DateTimeImmutable('2026-12-17'),
                    'int'                    => 7,
                    default                  => $parameter->getName(),
                };
            }
            $entity = $reflection->newInstanceArgs($arguments);
            self::assertSame(match (true) {
                $entity instanceof AiGuardDailyStat     => 'day',
                $entity instanceof AiGuardRdnsCandidate => 'entryId',
                $entity instanceof AiGuardRdnsNegative  => 'addrHash',
                default                                 => 'id',
            }, match (true) {
                $entity instanceof AiGuardDailyStat     => $entity->day,
                $entity instanceof AiGuardRdnsCandidate => $entity->entryId,
                $entity instanceof AiGuardRdnsNegative  => $entity->addrHash,
                default                                 => $entity->id,
            });
        }
    }

    #[Test]
    public function theSchemaListenerPrefixesAndPinsCollationsOnMysql(): void
    {
        foreach ([[new MySQL80Platform(), 'utf8mb4_0900_bin'], [new MariaDBPlatform(), 'utf8mb4_nopad_bin'], [new SQLitePlatform(), null]] as [$platform, $collation]) {
            $metadata = $this->load(AiGuardDecision::class, $platform);
            self::assertSame('x_ai_guard_decision', $metadata->getTableName());
            self::assertSame($collation, $metadata->fieldMappings['zone']->options['collation'] ?? null);
            self::assertNull($metadata->fieldMappings['routeName']->options['collation'] ?? null);
        }
        $other = new ClassMetadata(self::class);
        $other->setPrimaryTable(['name' => 'host_table']);
        (new SchemaMetadataListener('x_'))->loadClassMetadata(new LoadClassMetadataEventArgs($other, $this->manager(new MySQL80Platform())));
        self::assertSame('host_table', $other->getTableName());
    }

    #[Test]
    public function theZonePassSkipsWhatItCannotRead(): void
    {
        $empty = new ContainerBuilder();
        (new AiGuardZonePass())->process($empty);
        self::assertFalse($empty->hasParameter(AiGuardZonePass::ZONES_PARAMETER));
        $container = new ContainerBuilder();
        $container->setDefinition(PolicySet::class, new Definition(PolicySet::class, [[], null, [], null, []]));
        $container->setParameter(AiGuardZonePass::ZONES_PARAMETER, ['kb']);
        $container->setDefinition('missing', (new Definition('App\Missing\Controller'))->addTag('controller.service_arguments'));
        $container->setDefinition(PlainController::class, (new Definition(PlainController::class))->addTag('controller.service_arguments'));
        (new AiGuardZonePass())->process($container);
        self::assertSame([], $container->getDefinition(PolicySet::class)->getArgument(3));
    }

    /**
     * Loads the attribute metadata of an entity through the listener.
     *
     * @param class-string $class
     *
     * @return ClassMetadata<object>
     */
    private function load(string $class, AbstractPlatform $platform): ClassMetadata
    {
        $metadata = new ClassMetadata($class);
        $metadata->initializeReflection(new RuntimeReflectionService());
        (new AttributeDriver([dirname(__DIR__, 3) . '/src/Infrastructure/Doctrine/Entity']))->loadMetadataForClass($class, $metadata);
        (new SchemaMetadataListener('x_'))->loadClassMetadata(new LoadClassMetadataEventArgs($metadata, $this->manager($platform)));

        return $metadata;
    }

    private function manager(AbstractPlatform $platform): EntityManagerInterface
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('getDatabasePlatform')->willReturn($platform);
        $manager = $this->createStub(EntityManagerInterface::class);
        $manager->method('getConnection')->willReturn($connection);

        return $manager;
    }
}
