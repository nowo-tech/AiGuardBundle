<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Tests\Support;

use Closure;
use Psr\Cache\CacheItemInterface;
use Psr\Cache\CacheItemPoolInterface;
use RuntimeException;

use function in_array;

/**
 * A PSR-6 pool around another one (the shared "Redis" of the tests): records the reads and the saved keys in order,
 * runs a hook before a save (to interleave two refreshers), and can fail like an unreachable server: `broken` throws
 * with a message holding a fake DSN, `refuse` makes every save return false.
 */
final class HookedCachePool implements CacheItemPoolInterface
{
    /** @var list<string> */
    public array $reads = [];

    /** @var list<string> */
    public array $saved = [];

    public bool $broken = false;

    /** @var list<string> keys whose reads throw (the rest answer) */
    public array $brokenKeys = [];

    public bool $refuse = false;

    /** @var (Closure(string): void)|null */
    public ?Closure $beforeSave = null;

    public function __construct(public readonly CacheItemPoolInterface $inner)
    {
    }

    public function getItem(string $key): CacheItemInterface
    {
        $this->fail();
        if (in_array($key, $this->brokenKeys, true)) {
            throw new RuntimeException('Read timeout: redis://user:hunter2@redis.internal:6379');
        }
        $this->reads[] = $key;

        return $this->inner->getItem($key);
    }

    /**
     * @return iterable<string, CacheItemInterface>
     */
    public function getItems(array $keys = []): iterable
    {
        $items = [];
        foreach ($keys as $key) {
            $items[(string) $key] = $this->getItem((string) $key);
        }

        return $items;
    }

    public function hasItem(string $key): bool
    {
        $this->fail();

        return $this->inner->hasItem($key);
    }

    public function clear(): bool
    {
        return $this->inner->clear();
    }

    public function deleteItem(string $key): bool
    {
        return $this->inner->deleteItem($key);
    }

    public function deleteItems(array $keys): bool
    {
        return $this->inner->deleteItems($keys);
    }

    public function save(CacheItemInterface $item): bool
    {
        $this->fail();
        if ($this->refuse) {
            return false;
        }
        $hook = $this->beforeSave;
        if ($hook instanceof Closure) {
            $this->beforeSave = null;
            $hook($item->getKey());
        }
        $this->saved[] = $item->getKey();

        return $this->inner->save($item);
    }

    public function saveDeferred(CacheItemInterface $item): bool
    {
        return $this->save($item);
    }

    public function commit(): bool
    {
        return true;
    }

    private function fail(): void
    {
        if ($this->broken) {
            throw new RuntimeException('Connection refused: redis://user:hunter2@redis.internal:6379');
        }
    }
}
