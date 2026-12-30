<?php

declare(strict_types=1);

namespace Apacheborys\Yii3KeycloakBridge\Tests\Support;

use Apacheborys\Yii3KeycloakBridge\Console\KeycloakCommand;
use Apacheborys\Yii3KeycloakBridge\Settings;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\SimpleCache\CacheInterface;
use Yiisoft\Di\Container;
use Yiisoft\Di\ContainerConfig;
use Yiisoft\Test\Support\EventDispatcher\SimpleEventDispatcher;
use Yiisoft\Test\Support\SimpleCache\MemorySimpleCache;

/**
 * A Yii3 app with the bridge, as yiisoft/config would build it: the package's params with the app's merged over
 * them, the package's DI definitions, and the app's own services (a fake Keycloak as the PSR-18 client).
 */
final readonly class App
{
    public const string SECRET = 'test-secret-0123456789';

    public FakeKeycloak $keycloak;
    public SimpleEventDispatcher $dispatcher;
    public MemorySimpleCache $cache;

    /** @var array<string, mixed> */
    public array $params;

    /**
     * @param array<string, mixed> $bridge the app's params under Settings::PARAMS
     * @param array<string, mixed> $definitions the app's own definitions, over the package's
     * @param array<string, mixed> $replace top-level bridge keys set as they are, not merged
     */
    public function __construct(array $bridge = [], private array $definitions = [], array $replace = [])
    {
        $this->keycloak = new FakeKeycloak();
        $this->dispatcher = new SimpleEventDispatcher();
        $this->cache = new MemorySimpleCache();
        $params = self::packageParams();
        $params[Settings::PARAMS] = array_replace_recursive(
            is_array($params[Settings::PARAMS] ?? null) ? $params[Settings::PARAMS] : [],
            self::appParams(),
            $bridge,
        );
        $params[Settings::PARAMS] = [...$params[Settings::PARAMS], ...$replace];
        $this->params = $params;
    }

    public function container(): Container
    {
        $factory = new Psr17Factory();

        return new Container(ContainerConfig::create()->withDefinitions([
            ...$this->packageDefinitions(),
            ClientInterface::class => $this->keycloak,
            CacheInterface::class => $this->cache,
            EventDispatcherInterface::class => $this->dispatcher,
            ResponseFactoryInterface::class => $factory,
            StreamFactoryInterface::class => $factory,
            ...$this->definitions,
        ]));
    }

    /**
     * @return array<string, mixed>
     */
    public static function appParams(): array
    {
        return [
            'base_url' => FakeKeycloak::BASE_URL,
            'client_realm' => FakeKeycloak::REALM,
            'client_id' => 'yii3-client',
            'client_secret' => 'secret',
            'callsign' => 'yii3',
            'security' => [
                'allowed_issuers' => [FakeKeycloak::ISSUER],
                'allowed_audiences' => [FakeKeycloak::AUDIENCE],
            ],
            'user_entities' => [AppUser::class => [
                'realm' => FakeKeycloak::REALM,
                'attributes_map' => [[
                    'property' => 'id',
                    'attribute_name' => 'external_user_id',
                    'jwt_claim_name' => 'external_user_id',
                    'create_if_missing' => true,
                ]],
            ]],
            'events' => ['enabled' => true, 'secrets' => [self::SECRET]],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function packageParams(): array
    {
        $params = self::load('params.php', []);
        assert(is_array($params));

        /** @var array<string, mixed> $params */
        return $params;
    }

    /**
     * @return array<string, class-string<KeycloakCommand>> the command map the package adds to yiisoft/yii-console
     */
    public static function commands(): array
    {
        $console = self::packageParams()['yiisoft/yii-console'] ?? null;
        $commands = is_array($console) ? $console['commands'] ?? null : null;
        assert(is_array($commands));

        /** @var array<string, class-string<KeycloakCommand>> $commands */
        return $commands;
    }

    /**
     * @return array<array-key, mixed> the bridge's params, as the bridge reads them
     */
    public function bridgeParams(): array
    {
        return $this->params[Settings::PARAMS];
    }

    /**
     * @return list<mixed> the package's routes for these params
     */
    public function routes(): array
    {
        /** @var list<mixed> */
        return self::load('routes.php', $this->params);
    }

    /**
     * @return array<string, mixed>
     */
    private function packageDefinitions(): array
    {
        /** @var array<string, mixed> */
        return self::load('di.php', $this->params);
    }

    /**
     * Requires a config file with $params in scope, as yiisoft/config does.
     *
     * @param array<string, mixed> $params
     */
    private static function load(string $file, array $params): mixed
    {
        return require __DIR__ . '/../../config/' . $file;
    }
}
