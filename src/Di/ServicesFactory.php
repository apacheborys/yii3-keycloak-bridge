<?php

declare(strict_types=1);

namespace Apacheborys\Yii3KeycloakBridge\Di;

use Apacheborys\KeycloakBridgeCore\Assembly\BridgeServices;
use Apacheborys\KeycloakBridgeCore\Config\BridgeConfig;
use Apacheborys\KeycloakBridgeCore\Events\JobLockInterface;
use Apacheborys\KeycloakBridgeCore\Events\Psr14EventSink;
use Apacheborys\KeycloakBridgeCore\Migration\PasswordSealer;
use Apacheborys\Yii3KeycloakBridge\Events\YiiMutexJobLock;
use Apacheborys\Yii3KeycloakBridge\Migration\PdoPasswordForwardStore;
use Apacheborys\Yii3KeycloakBridge\Settings;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Psr7\HttpFactory;
use LogicException;
use PDO;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Container\ContainerInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Psr\SimpleCache\CacheInterface;
use Yiisoft\Cache\ArrayCache;
use Yiisoft\Cache\NullCache;
use Yiisoft\Mutex\MutexFactoryInterface;

/**
 * Builds the core's BridgeServices from the app's container (TDD-006 §4.4.1, §4.6):
 *
 * - the PSR-18 client of the container, else Guzzle with the configured timeouts;
 * - the container's PSR-17 factories, else Guzzle's (the app-api template binds its factories for the web only,
 *   and the commands need them too);
 * - the cache under the `cache` param: a PSR-16 cache, or a PSR-6 pool;
 * - the container's PSR-14 dispatcher for the events, and its logger when it has one;
 * - custom mappers from the container.
 *
 * @internal
 */
final class ServicesFactory
{
    public static function create(ContainerInterface $container, Settings $settings): BridgeServices
    {
        return new BridgeServices(
            $settings->config,
            self::httpClient($container, $settings->config),
            self::httpFactory($container, RequestFactoryInterface::class),
            self::httpFactory($container, StreamFactoryInterface::class),
            self::cache($container, $settings->cache),
            new Psr14EventSink(self::get($container, EventDispatcherInterface::class)),
            self::optional($container, LoggerInterface::class) ?? new NullLogger(),
            static function (string $class) use ($container): object {
                $mapper = $container->get($class);

                // The core refuses an object that is not a mapper, naming the class.
                return is_object($mapper) ? $mapper : new \stdClass();
            },
        );
    }

    public static function httpClient(ContainerInterface $container, BridgeConfig $config): ClientInterface
    {
        return $container->has(ClientInterface::class)
            ? self::get($container, ClientInterface::class)
            : new GuzzleClient(['timeout' => $config->httpTimeout, 'connect_timeout' => $config->httpConnectTimeout]);
    }

    /**
     * @template T of RequestFactoryInterface|StreamFactoryInterface
     *
     * @param class-string<T> $interface
     *
     * @return T
     */
    public static function httpFactory(ContainerInterface $container, string $interface): object
    {
        if ($container->has($interface)) {
            return self::get($container, $interface);
        }

        $factory = new HttpFactory();
        \assert($factory instanceof $interface);

        return $factory;
    }

    /**
     * True for the caches that keep nothing between processes, by class name: the bridge does not require
     * yiisoft/cache, so it does not import it.
     */
    public static function isInMemory(CacheItemPoolInterface|CacheInterface $cache): bool
    {
        return in_array($cache::class, [ArrayCache::class, NullCache::class], true);
    }

    public static function cache(ContainerInterface $container, string $id): CacheItemPoolInterface|CacheInterface
    {
        $cache = $container->get($id);
        if (!$cache instanceof CacheInterface && !$cache instanceof CacheItemPoolInterface) {
            throw new LogicException(sprintf(
                '%s.cache names "%s", which is a %s: it must be a PSR-16 cache or a PSR-6 pool.',
                Settings::PARAMS,
                $id,
                get_debug_type($cache),
            ));
        }

        return $cache;
    }

    /**
     * The forward table on the PDO the `migration.forward.pdo` param names, sealed with `migration.forward.secret`.
     */
    public static function passwordForwardStore(
        ContainerInterface $container,
        Settings $settings,
    ): PdoPasswordForwardStore {
        $migration = $settings->migration;
        if (strlen($migration->secret) < 16) {
            throw new LogicException(sprintf(
                '%s.migration.forward.secret must be at least 16 bytes long.',
                Settings::PARAMS,
            ));
        }

        $pdo = $container->get($migration->pdo);
        if (!$pdo instanceof PDO) {
            throw new LogicException(sprintf(
                '%s.migration.forward.pdo names "%s", which is a %s: it must be a PDO.',
                Settings::PARAMS,
                $migration->pdo,
                get_debug_type($pdo),
            ));
        }

        return new PdoPasswordForwardStore(
            $pdo,
            new PasswordSealer($migration->secret),
            $migration->table,
            self::optional($container, LoggerInterface::class) ?? new NullLogger(),
        );
    }

    /**
     * The app's JobLockInterface when it binds one, else a lock on its yiisoft/mutex, else none.
     */
    public static function jobLock(ContainerInterface $container): ?JobLockInterface
    {
        $mutexes = self::optional($container, MutexFactoryInterface::class);

        return self::optional($container, JobLockInterface::class)
            ?? ($mutexes === null ? null : new YiiMutexJobLock($mutexes));
    }

    /**
     * The app's entry, when it binds one.
     *
     * @template T of object
     *
     * @param class-string<T> $id
     *
     * @return ?T
     */
    public static function optional(ContainerInterface $container, string $id): ?object
    {
        return $container->has($id) ? self::get($container, $id) : null;
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $id
     *
     * @return T
     */
    private static function get(ContainerInterface $container, string $id): object
    {
        $service = $container->get($id);
        if (!$service instanceof $id) {
            throw new LogicException(sprintf('The container gives a %s for %s.', get_debug_type($service), $id));
        }

        return $service;
    }
}
