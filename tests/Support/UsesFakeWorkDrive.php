<?php

namespace Joytekmotion\Zoho\Workdrive\Tests\Support;

use Illuminate\Container\Container;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Facade;
use Joytekmotion\Zoho\Oauth\Contracts\Client;

trait UsesFakeWorkDrive
{
    protected static FakeWorkDrive $server;
    protected static Factory $http;

    /**
     * Point the Http facade at a fresh fake WorkDrive server.
     */
    protected static function bootFakeWorkDrive(): FakeWorkDrive
    {
        $container = new Container();
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($container);

        self::$server = new FakeWorkDrive();
        self::$http = new Factory();
        self::$http->preventStrayRequests();
        $server = self::$server;
        self::$http->fake(fn ($request) => $server($request));
        $container->instance(Factory::class, self::$http);

        return self::$server;
    }

    /**
     * Replace the fake server with another handler (the first matching fake always wins, so use a new factory).
     */
    protected static function replaceHttpFake(callable $handler): void
    {
        $container = new Container();
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($container);
        self::$http = new Factory();
        self::$http->fake(fn ($request) => $handler($request));
        $container->instance(Factory::class, self::$http);
    }

    protected static function fakeClient(): Client
    {
        return new class implements Client {
            public function generateAccessToken(): string
            {
                return 'test-access-token';
            }
        };
    }
}
