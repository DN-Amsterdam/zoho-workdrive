<?php

namespace Joytekmotion\Zoho\Workdrive\Tests;

use Illuminate\Container\Container;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Http;
use Joytekmotion\Zoho\Workdrive\CachedSelfClient;
use PHPUnit\Framework\TestCase;

class CachedSelfClientTest extends TestCase
{
    private const OAUTH_BASE_URL = 'https://accounts.example.com';

    private Factory $http;

    private InMemoryCache $cache;

    protected function setUp(): void
    {
        parent::setUp();

        $container = new Container();
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($container);

        $this->cache = new InMemoryCache();
        $container->instance('cache', $this->cache);
        $this->http = new Factory();
        $this->http->preventStrayRequests();
        $container->instance(Factory::class, $this->http);
    }

    public function testItCachesAccessTokensAcrossClientInstances(): void
    {
        $requestCount = 0;
        Http::fake(function (Request $request) use (&$requestCount) {
            $requestCount++;

            return Http::response(['access_token' => 'cached-token', 'expires_in' => 600]);
        });

        self::assertSame('cached-token', $this->client()->generateAccessToken());
        self::assertSame('cached-token', $this->client()->generateAccessToken());
        self::assertSame(1, $requestCount);
        self::assertGreaterThan(500, $this->cache->lastTtl);
        self::assertLessThanOrEqual(540, $this->cache->lastTtl);
    }

    public function testItKeepsTokensForDifferentCredentialsSeparate(): void
    {
        $requestCount = 0;
        Http::fake(function (Request $request) use (&$requestCount) {
            $requestCount++;

            return Http::response([
                'access_token' => 'token-' . $requestCount,
                'expires_in' => 3600,
            ]);
        });

        self::assertSame('token-1', $this->client()->generateAccessToken());
        self::assertSame('token-2', $this->client(refreshToken: 'another-refresh-token')->generateAccessToken());
        self::assertSame('token-1', $this->client()->generateAccessToken());
        self::assertSame(2, $requestCount);
    }

    public function testItDoesNotCacheTokensWithMissingOrShortExpiry(): void
    {
        $responses = [
            ['access_token' => 'short-lived-token', 'expires_in' => 60],
            ['access_token' => 'no-expiry-token'],
            ['access_token' => 'cacheable-token', 'expires_in' => 3600],
        ];
        $requestCount = 0;
        Http::fake(function (Request $request) use (&$requestCount, $responses) {
            return Http::response($responses[$requestCount++]);
        });

        $client = $this->client();

        self::assertSame('short-lived-token', $client->generateAccessToken());
        self::assertSame('no-expiry-token', $client->generateAccessToken());
        self::assertSame('cacheable-token', $client->generateAccessToken());
        self::assertSame('cacheable-token', $client->generateAccessToken());
        self::assertSame(3, $requestCount);
    }

    public function testARefreshFailureDoesNotCacheATokenAndReleasesTheLock(): void
    {
        $requestCount = 0;
        Http::fake(function (Request $request) use (&$requestCount) {
            $requestCount++;

            if ($requestCount === 1) {
                return Http::response(['error' => 'temporarily unavailable'], 500);
            }

            return Http::response(['access_token' => 'recovered-token', 'expires_in' => 3600]);
        });

        $client = $this->client();

        try {
            $client->generateAccessToken();
            self::fail('Expected the failed refresh to throw');
        } catch (\Illuminate\Http\Client\RequestException) {
        }

        self::assertSame('recovered-token', $client->generateAccessToken());
        self::assertSame('recovered-token', $client->generateAccessToken());
        self::assertSame(2, $requestCount);
    }

    public function testItRefreshesTokensFromARegionalOAuthHost(): void
    {
        Http::fake(function (Request $request) {
            self::assertSame('https://accounts.zoho.eu/oauth/v2/token', $request->url());

            return Http::response(['access_token' => 'eu-token', 'expires_in' => 600]);
        });

        self::assertSame('eu-token', $this->client(baseUrl: 'https://accounts.zoho.eu')->generateAccessToken());
    }

    private function client(
        string $clientId = 'client-id',
        string $clientSecret = 'client-secret',
        string $refreshToken = 'refresh-token',
        string $baseUrl = self::OAUTH_BASE_URL,
    ): CachedSelfClient {
        return new CachedSelfClient($baseUrl, $clientId, $clientSecret, $refreshToken);
    }
}

class InMemoryCache
{
    private array $values = [];

    private array $locks = [];

    public ?int $lastTtl = null;

    public function get(string $key): mixed
    {
        if (!isset($this->values[$key])) {
            return null;
        }

        if ($this->values[$key]['expires_at'] <= hrtime(true)) {
            unset($this->values[$key]);

            return null;
        }

        return $this->values[$key]['value'];
    }

    public function put(string $key, mixed $value, int $seconds): void
    {
        $this->lastTtl = $seconds;
        $this->values[$key] = [
            'value' => $value,
            'expires_at' => hrtime(true) + ($seconds * 1_000_000_000),
        ];
    }

    public function lock(string $key, int $seconds): InMemoryCacheLock
    {
        return new InMemoryCacheLock($this, $key);
    }

    public function acquireLock(string $key): bool
    {
        if (isset($this->locks[$key])) {
            return false;
        }

        $this->locks[$key] = true;

        return true;
    }

    public function releaseLock(string $key): void
    {
        unset($this->locks[$key]);
    }
}

class InMemoryCacheLock
{
    public function __construct(
        private InMemoryCache $cache,
        private string $key,
    ) {
    }

    public function block(int $seconds, callable $callback): mixed
    {
        if (!$this->cache->acquireLock($this->key)) {
            throw new \RuntimeException('Unable to acquire cache lock');
        }

        try {
            return $callback();
        } finally {
            $this->cache->releaseLock($this->key);
        }
    }
}