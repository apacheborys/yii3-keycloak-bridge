<?php

declare(strict_types=1);

namespace Apacheborys\Yii3KeycloakBridge\Tests\Unit;

use Apacheborys\KeycloakBridgeCore\Jwt\JwtAuthenticationFailure;
use Apacheborys\KeycloakPhpClient\Cache\SimpleCachePool;
use Apacheborys\KeycloakPhpClient\Mapper\LocalKeycloakUserBridgeMapperInterface;
use Apacheborys\Yii3KeycloakBridge\Di\ServicesFactory;
use Apacheborys\Yii3KeycloakBridge\Settings;
use Apacheborys\Yii3KeycloakBridge\Tests\Support\App;
use Apacheborys\Yii3KeycloakBridge\Tests\Support\AppUser;
use Apacheborys\Yii3KeycloakBridge\Tests\Support\FakeKeycloak;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Psr7\HttpFactory;
use InvalidArgumentException;
use LogicException;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Request;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Log\LoggerInterface;
use Psr\SimpleCache\CacheInterface;
use stdClass;
use Yiisoft\Cache\ArrayCache;
use Yiisoft\Cache\NullCache;
use Yiisoft\Test\Support\Container\SimpleContainer;
use Yiisoft\Test\Support\EventDispatcher\SimpleEventDispatcher;
use Yiisoft\Test\Support\Log\SimpleLogger;
use Yiisoft\Test\Support\SimpleCache\MemorySimpleCache;

/**
 * What the bridge takes from the app's container, and what it falls back to (TDD-006 §4.4.1).
 */
final class ServicesFactoryTest extends TestCase
{
    public function testUsesTheContainersClientFactoriesAndLogger(): void
    {
        $keycloak = new FakeKeycloak();
        $logger = new SimpleLogger();
        $factory = new Psr17Factory();
        $services = ServicesFactory::create(self::container([
            ClientInterface::class => $keycloak,
            RequestFactoryInterface::class => $factory,
            StreamFactoryInterface::class => $factory,
            LoggerInterface::class => $logger,
        ]), self::settings());

        $services->signingKeyRefresher()->refresh(['users']);
        try {
            $services->jwtRequestAuthenticator()->authenticate(
                'Bearer ' . FakeKeycloak::token(['iss' => 'http://other.test']),
            );
        } catch (JwtAuthenticationFailure) {
        }

        self::assertNotSame([], $keycloak->requests);
        self::assertNotSame([], $logger->getMessages(), "The refusal is logged to the container's logger.");
        self::assertInstanceOf(Request::class, $keycloak->requests[0]);
    }

    public function testFallsBackToGuzzleWithTheConfiguredTimeouts(): void
    {
        $config = self::settings(['http' => ['timeout' => 2.5, 'connect_timeout' => 1]])->config;

        $client = ServicesFactory::httpClient(self::container(), $config);

        self::assertInstanceOf(GuzzleClient::class, $client);
        self::assertSame(2.5, $client->getConfig('timeout'));
        self::assertSame(1.0, $client->getConfig('connect_timeout'));
    }

    public function testFallsBackToGuzzlesFactories(): void
    {
        $factory = new Psr17Factory();

        self::assertInstanceOf(
            HttpFactory::class,
            ServicesFactory::httpFactory(self::container(), RequestFactoryInterface::class),
        );
        self::assertInstanceOf(
            HttpFactory::class,
            ServicesFactory::httpFactory(self::container(), StreamFactoryInterface::class),
        );
        self::assertSame(
            $factory,
            ServicesFactory::httpFactory(
                self::container([StreamFactoryInterface::class => $factory]),
                StreamFactoryInterface::class,
            ),
        );
    }

    public function testBuildsWithoutALogger(): void
    {
        $keycloak = new FakeKeycloak();

        ServicesFactory::create(self::container([ClientInterface::class => $keycloak]), self::settings())
            ->signingKeyRefresher()
            ->refresh(['users']);

        self::assertNotSame([], $keycloak->requests);
    }

    public function testWrapsThePsr16CacheAndTakesAPsr6PoolAsItIs(): void
    {
        self::assertInstanceOf(
            SimpleCachePool::class,
            ServicesFactory::create(self::container(), self::settings())->cachePool(),
        );

        $pool = new SimpleCachePool(new MemorySimpleCache());
        $services = ServicesFactory::create(
            self::container(['app.pool' => $pool]),
            self::settings(['cache' => 'app.pool']),
        );
        self::assertSame($pool, $services->cachePool());
    }

    public function testRefusesACacheThatIsNotACache(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIs(
            'apacheborys/yii3-keycloak-bridge.cache names "app.cache", which is a stdClass: it must be a PSR-16 cache '
            . 'or a PSR-6 pool.',
        );

        ServicesFactory::create(
            self::container(['app.cache' => new stdClass()]),
            self::settings(['cache' => 'app.cache']),
        );
    }

    public function testRefusesAContainerEntryOfTheWrongType(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIs('The container gives a stdClass for ' . EventDispatcherInterface::class . '.');

        ServicesFactory::create(self::container([EventDispatcherInterface::class => new stdClass()]), self::settings());
    }

    public function testTakesCustomMappersFromTheContainer(): void
    {
        $settings = self::settings(
            ['user_entities' => [AppUser::class => ['realm' => 'users', 'mapper' => 'app.mapper']]],
        );

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs(sprintf(
            'The mapper "app.mapper" does not implement %s.',
            LocalKeycloakUserBridgeMapperInterface::class,
        ));

        ServicesFactory::create(self::container(['app.mapper' => 'not an object']), $settings)->keycloakService();
    }

    public function testKnowsTheCachesThatKeepNothing(): void
    {
        self::assertTrue(ServicesFactory::isInMemory(new ArrayCache()));
        self::assertTrue(ServicesFactory::isInMemory(new NullCache()));
        self::assertFalse(ServicesFactory::isInMemory(new MemorySimpleCache()));
    }

    public function testReadsTheBridgeKeysWithTheirDefaults(): void
    {
        $settings = self::settings(['security' => ['user' => 'repository'], 'cache' => 'app.cache']);

        self::assertSame(Settings::USER_REPOSITORY, $settings->userMode);
        self::assertSame('app.cache', $settings->cache);
        self::assertSame(CacheInterface::class, self::settings()->cache);
        self::assertSame(Settings::USER_TOKEN, self::settings()->userMode);
    }

    public function testABlankCacheIdIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('apacheborys/yii3-keycloak-bridge.cache must be a non-blank string.');

        self::settings(['cache' => ' ']);
    }

    /**
     * @param array<string, mixed> $override
     */
    private static function settings(array $override = []): Settings
    {
        return Settings::fromParams(array_replace_recursive(App::appParams(), $override));
    }

    /**
     * @param array<string, mixed> $entries
     */
    private static function container(array $entries = []): SimpleContainer
    {
        return new SimpleContainer([
            CacheInterface::class => new MemorySimpleCache(),
            EventDispatcherInterface::class => new SimpleEventDispatcher(),
            ...$entries,
        ]);
    }
}
