<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Tests\Support;

use Doctrine\Common\EventManager;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\MariaDBPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Tools\DsnParser;
use Doctrine\ORM\Configuration;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Events;
use Doctrine\ORM\Mapping\Driver\AttributeDriver;
use Doctrine\ORM\Mapping\Driver\SimplifiedXmlDriver;
use Doctrine\ORM\Tools\SchemaTool;
use Nowo\AiGuardBundle\Infrastructure\Dbal\ConnectionOnlyRegistry;
use Nowo\AiGuardBundle\Infrastructure\Dbal\DbalWriteRunner;
use Nowo\AiGuardBundle\Infrastructure\Doctrine\SchemaMetadataListener;
use Nowo\TransactionDoctrine\DoctrineTransactionRunner;
use Nowo\TransactionDoctrine\WriteUnit\WriteUnit;
use Nowo\TransactionDoctrine\WriteUnit\WriteUnitPolicy;
use UnexpectedValueException;

use function dirname;
use function getenv;
use function is_dir;
use function is_numeric;
use function is_string;
use function mkdir;
use function sys_get_temp_dir;

use const PHP_VERSION_ID;

/**
 * The test database: `NOWO_TEST_DATABASE_URL` (CI matrix: MySQL 8.4, MariaDB 11.4, PostgreSQL 17) or a SQLite file.
 */
final class TestDatabase
{
    /** Entity namespace. */
    public const ENTITIES = 'Nowo\AiGuardBundle\Infrastructure\Doctrine\Entity';

    /**
     * The database URL.
     */
    public static function url(): string
    {
        $url = getenv('NOWO_TEST_DATABASE_URL');
        if (is_string($url) && $url !== '') {
            return $url;
        }
        $dir = sys_get_temp_dir() . '/nowo-ai-guard-tests';
        if (!is_dir($dir)) {
            mkdir($dir, 0o777, true);
        }

        return 'sqlite:///' . $dir . '/test.sqlite';
    }

    /**
     * A new connection.
     */
    public static function connection(): Connection
    {
        return DriverManager::getConnection((new DsnParser(['mysql' => 'pdo_mysql', 'pgsql' => 'pdo_pgsql', 'sqlite' => 'pdo_sqlite']))->parse(self::url()));
    }

    /**
     * An entity manager with the bundle's mapping.
     */
    public static function entityManager(Connection $connection, string $mapping = 'xml', string $prefix = 'nowo_'): EntityManager
    {
        $config = new Configuration();
        $config->setMetadataDriverImpl($mapping === 'xml'
            ? new SimplifiedXmlDriver([dirname(__DIR__, 2) . '/src/Resources/config/doctrine' => self::ENTITIES])
            : new AttributeDriver([dirname(__DIR__, 2) . '/src/Infrastructure/Doctrine/Entity']));
        $config->setProxyDir(sys_get_temp_dir() . '/nowo-ai-guard-proxies');
        $config->setProxyNamespace('NowoAiGuardProxies');
        $config->setAutoGenerateProxyClasses(true);
        if (PHP_VERSION_ID >= 80400) {
            $config->enableNativeLazyObjects(true);
        }
        $events = new EventManager();
        $events->addEventListener([Events::loadClassMetadata], new SchemaMetadataListener($prefix));

        return new EntityManager($connection, $config, $events);
    }

    /**
     * Drops and creates the bundle's tables.
     */
    public static function reset(EntityManager $manager): void
    {
        $tool    = new SchemaTool($manager);
        $classes = $manager->getMetadataFactory()->getAllMetadata();
        $tool->dropSchema($classes);
        $tool->createSchema($classes);
    }

    /**
     * A fresh database.
     *
     * @return array{0: Connection, 1: EntityManager}
     */
    public static function fresh(string $mapping = 'xml', string $prefix = 'nowo_'): array
    {
        $connection = self::connection();
        $manager    = self::entityManager($connection, $mapping, $prefix);
        self::reset($manager);

        return [$connection, $manager];
    }

    /**
     * The bundle's write runner on a connection (transaction-doctrine write unit, 3 attempts).
     */
    public static function writer(Connection $connection): DbalWriteRunner
    {
        return new DbalWriteRunner(
            new WriteUnit(new ConnectionOnlyRegistry($connection), new WriteUnitPolicy(3)),
            DoctrineTransactionRunner::forConnection($connection, 1),
        );
    }

    /**
     * A numeric scalar read from the database, as an integer.
     */
    public static function number(mixed $value): int
    {
        if (!is_numeric($value)) {
            throw new UnexpectedValueException('Not a number.');
        }

        return (int) $value;
    }

    /**
     * Whether the database is a real server (not SQLite).
     */
    public static function isServer(): bool
    {
        $url = getenv('NOWO_TEST_DATABASE_URL');

        return is_string($url) && $url !== '';
    }

    /**
     * The platform family: `mysql`, `mariadb`, `postgresql` or `sqlite`.
     */
    public static function family(Connection $connection): string
    {
        $platform = $connection->getDatabasePlatform();

        return match (true) {
            $platform instanceof MariaDBPlatform       => 'mariadb',
            $platform instanceof AbstractMySQLPlatform => 'mysql',
            $platform instanceof PostgreSQLPlatform    => 'postgresql',
            default                                    => 'sqlite',
        };
    }
}
