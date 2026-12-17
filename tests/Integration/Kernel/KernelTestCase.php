<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Tests\Integration\Kernel;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Nowo\AiGuardBundle\Domain\Catalog\SourceRanges;
use Nowo\AiGuardBundle\Infrastructure\Catalog\JsonFileRangesStore;
use Nowo\AiGuardBundle\Tests\Fixtures\Host\RecordingLogger;
use Nowo\AiGuardBundle\Tests\Support\TestDatabase;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

use function sys_get_temp_dir;

/**
 * Boots {@see TestKernel}, creates the bundle's tables, writes ranges, sends requests (with `kernel.terminate`) and
 * runs commands. Compiled containers of a previous run are removed once per class.
 */
abstract class KernelTestCase extends TestCase
{
    protected ?TestKernel $kernel = null;

    public static function setUpBeforeClass(): void
    {
        (new Filesystem())->remove(sys_get_temp_dir() . '/nowo-ai-guard-kernel');
    }

    protected function tearDown(): void
    {
        $this->kernel?->shutdown();
        $this->kernel = null;
    }

    /**
     * Boots a kernel.
     *
     * @param array<string, mixed> $config
     * @param array<string, bool> $features
     * @param 'ddd'|'standard' $host
     */
    protected function boot(array $config = [], array $features = [], string $host = 'standard', bool $schema = true): ContainerInterface
    {
        $this->kernel?->shutdown();
        $this->kernel = new TestKernel($config, $features, $host);
        $this->kernel->boot();
        (new Filesystem())->remove($this->kernel->ranges());
        if ($schema) {
            $manager = $this->container()->get('nowo_ai_guard.entity_manager');
            self::assertInstanceOf(EntityManagerInterface::class, $manager);
            $tool    = new SchemaTool($manager);
            $classes = $manager->getMetadataFactory()->getAllMetadata();
            $tool->dropSchema($classes);
            $tool->createSchema($classes);
        }

        return $this->container();
    }

    /**
     * The test container.
     *
     * @phpstan-impure
     */
    protected function container(): ContainerInterface
    {
        self::assertNotNull($this->kernel);
        $container = $this->kernel->getContainer()->get('test.service_container');
        self::assertInstanceOf(ContainerInterface::class, $container);

        return $container;
    }

    /**
     * A service of the expected class.
     *
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    protected function service(string $id, string $class): object
    {
        $service = $this->container()->get($id);
        self::assertInstanceOf($class, $service);

        return $service;
    }

    /**
     * The bundle's connection.
     */
    protected function connection(): Connection
    {
        return $this->service('nowo_ai_guard.connection', Connection::class);
    }

    /**
     * The mock clock.
     */
    protected function clock(): MockClock
    {
        return $this->service('test.mock_clock', MockClock::class);
    }

    /**
     * The recording logger.
     */
    protected function logger(): RecordingLogger
    {
        return $this->service('logger', RecordingLogger::class);
    }

    /**
     * Stores accepted ranges in the kernel's ranges file.
     *
     * @param array<string, SourceRanges> $ranges
     */
    protected function storeRanges(array $ranges): void
    {
        self::assertNotNull($this->kernel);
        (new JsonFileRangesStore($this->kernel->ranges()))->save($ranges);
    }

    /**
     * Sends one request through the kernel, `kernel.terminate` included.
     *
     * @param array<string, string> $server
     */
    protected function request(string $uri, string $userAgent = 'Mozilla/5.0', string $ip = '192.0.2.10', array $server = []): Response
    {
        self::assertNotNull($this->kernel);
        $request  = Request::create($uri, 'GET', [], [], [], ['REMOTE_ADDR' => $ip, 'HTTP_USER_AGENT' => $userAgent] + $server);
        $response = $this->kernel->handle($request);
        $this->kernel->terminate($request, $response);

        return $response;
    }

    /**
     * Runs a command.
     *
     * @param array<string, mixed> $input
     *
     * @return array{0: int, 1: string}
     */
    protected function command(string $name, array $input = []): array
    {
        self::assertNotNull($this->kernel);
        $application = new Application($this->kernel);
        $tester      = new CommandTester($application->find($name));
        $code        = $tester->execute($input);

        return [$code, $tester->getDisplay()];
    }

    /**
     * Count of rows of a bundle table.
     */
    protected function rows(string $table, string $where = '1 = 1'): int
    {
        return TestDatabase::number($this->connection()->fetchOne('SELECT COUNT(*) FROM nowo_' . $table . ' WHERE ' . $where));
    }
}
