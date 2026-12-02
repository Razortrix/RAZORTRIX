<?php

declare(strict_types=1);

namespace MedCare\Tests;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Predis\Client;
use Predis\Connection\ConnectionException;
use RedisCache;

/**
 * classes/RedisCache.php against an in-memory fake Redis: no Redis server and
 * no database needed.
 */
#[Group('cache')]
final class RedisCacheTest extends TestCase
{
    private const TTL = ['patients' => 60, 'invoices' => 60];

    public static function setUpBeforeClass(): void
    {
        require_once dirname(__DIR__) . '/vendor/autoload.php';
        require_once dirname(__DIR__) . '/classes/RedisCache.php';
    }

    #[Test]
    public function aDisabledCacheAlwaysRunsTheLoader(): void
    {
        $cache = RedisCache::disabled();
        $calls = 0;
        $load  = static function () use (&$calls): array {
            $calls++;
            return [['id' => '1']];
        };

        self::assertSame([['id' => '1']], $cache->rememberForTenant(1, 'patients', 'q', $load));
        self::assertSame([['id' => '1']], $cache->rememberForTenant(1, 'patients', 'q', $load));
        self::assertSame(2, $calls);
    }

    #[Test]
    public function aSecondCallIsServedFromTheCache(): void
    {
        $cache = RedisCache::withClient(new FakeRedis(), self::TTL);
        $calls = 0;
        $rows  = [['id' => '7', 'first_name' => 'Ana', 'last_name' => 'Lee']];
        $load  = static function () use (&$calls, $rows): array {
            $calls++;
            return $rows;
        };

        self::assertSame($rows, $cache->rememberForTenant(1, 'patients', 'q', $load));
        self::assertSame($rows, $cache->rememberForTenant(1, 'patients', 'q', $load));
        self::assertSame(1, $calls);
    }

    #[Test]
    public function tenantsNeverShareAnEntry(): void
    {
        $redis = new FakeRedis();
        $cache = RedisCache::withClient($redis, self::TTL);

        $cache->rememberForTenant(1, 'patients', 'same query', static fn (): array => [['tenant_id' => '1']]);
        $rows = $cache->rememberForTenant(2, 'patients', 'same query', static fn (): array => [['tenant_id' => '2']]);

        self::assertSame([['tenant_id' => '2']], $rows);

        $keys = array_keys($redis->store);
        self::assertCount(2, $keys);
        self::assertStringStartsWith('t1:patients:', $keys[0]);
        self::assertStringStartsWith('t2:patients:', $keys[1]);
    }

    #[Test]
    public function keysHoldAHashNotTheSearchKeyword(): void
    {
        $redis = new FakeRedis();
        $cache = RedisCache::withClient($redis, self::TTL);

        $cache->rememberForTenant(1, 'patients', 'Tan Wei Ming S1234567D', static fn (): array => []);

        $key = (string) array_key_first($redis->store);
        self::assertMatchesRegularExpression('/^t1:patients:v0:[0-9a-f]{64}$/D', $key);
        self::assertStringNotContainsString('Tan', $key);
        self::assertSame(60, $redis->ttl[$key]);
    }

    #[Test]
    public function aFailedQueryIsNotCached(): void
    {
        $redis = new FakeRedis();
        $cache = RedisCache::withClient($redis, self::TTL);

        self::assertNull($cache->rememberForTenant(1, 'patients', 'q', static fn (): ?array => null));
        self::assertSame([], $redis->store);
        self::assertSame([['id' => '1']], $cache->rememberForTenant(1, 'patients', 'q', static fn (): array => [['id' => '1']]));
    }

    #[Test]
    public function invalidatingATenantReloadsOnlyThatTenant(): void
    {
        $cache = RedisCache::withClient(new FakeRedis(), self::TTL);

        $cache->rememberForTenant(1, 'patients', 'q', static fn (): array => ['old']);
        $cache->rememberForTenant(2, 'patients', 'q', static fn (): array => ['tenant 2']);

        $cache->invalidateTenant(1, 'patients');

        self::assertSame(['new'], $cache->rememberForTenant(1, 'patients', 'q', static fn (): array => ['new']));
        self::assertSame(['tenant 2'], $cache->rememberForTenant(2, 'patients', 'q', static fn (): array => ['changed']));
        // Another scope of the same tenant is untouched.
        $cache->rememberForTenant(1, 'invoices', 'q', static fn (): array => ['inv']);
        self::assertSame(['inv'], $cache->rememberForTenant(1, 'invoices', 'q', static fn (): array => ['changed']));
    }

    #[Test]
    public function aZeroTtlDisablesThatScope(): void
    {
        $redis = new FakeRedis();
        $cache = RedisCache::withClient($redis, ['patients' => 0]);

        $cache->rememberForTenant(1, 'patients', 'q', static fn (): array => ['x']);

        self::assertSame([], $redis->store);
    }

    #[Test]
    public function aRedisOutageFallsBackToTheDatabaseAndStopsCallingRedis(): void
    {
        $this->expectErrorLog();

        $redis = new FakeRedis();
        $redis->down = true;
        $cache = RedisCache::withClient($redis, self::TTL);

        self::assertSame(['db'], $cache->rememberForTenant(1, 'patients', 'q', static fn (): array => ['db']));
        self::assertSame(['db 2'], $cache->rememberForTenant(1, 'patients', 'q', static fn (): array => ['db 2']));
        $cache->invalidateTenant(1, 'patients');

        // Only the first call reached Redis; after it the cache is off for the request.
        self::assertSame(1, $redis->calls);
    }

    #[Test]
    public function aCorruptEntryIsReplaced(): void
    {
        $redis = new FakeRedis();
        $cache = RedisCache::withClient($redis, self::TTL);
        $cache->rememberForTenant(1, 'patients', 'q', static fn (): array => ['first']);

        $key = (string) array_key_first($redis->store);
        $redis->store[$key] = 'not json';

        self::assertSame(['fresh'], $cache->rememberForTenant(1, 'patients', 'q', static fn (): array => ['fresh']));
        self::assertSame('["fresh"]', $redis->store[$key]);
    }
}

/**
 * The Redis commands RedisCache uses (GET, SETEX, INCR), in memory. Extends the
 * real client so it satisfies Predis\ClientInterface; it never connects.
 */
final class FakeRedis extends Client
{
    /** @var array<string, string> */
    public array $store = [];

    /** @var array<string, int> */
    public array $ttl = [];

    public bool $down = false;

    public int $calls = 0;

    /**
     * @param string       $commandID
     * @param array<mixed> $arguments
     */
    public function __call($commandID, $arguments): mixed
    {
        $this->calls++;
        if ($this->down) {
            throw new ConnectionException($this->getConnection(), 'Connection refused');
        }

        return match (strtolower($commandID)) {
            'get'   => $this->store[$arguments[0]] ?? null,
            'setex' => $this->storeWithTtl(...$arguments),
            'incr'  => $this->increment($arguments[0]),
        };
    }

    private function storeWithTtl(string $key, int $ttl, string $value): string
    {
        $this->store[$key] = $value;
        $this->ttl[$key]   = $ttl;

        return 'OK';
    }

    private function increment(string $key): int
    {
        $this->store[$key] = (string) ((int) ($this->store[$key] ?? 0) + 1);

        return (int) $this->store[$key];
    }
}
