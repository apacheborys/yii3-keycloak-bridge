<?php

declare(strict_types=1);

namespace Apacheborys\Yii3KeycloakBridge\Tests\Integration;

use Apacheborys\KeycloakBridgeCore\Events\JobLeaseInterface;
use Apacheborys\KeycloakBridgeCore\Events\JobLockInterface;
use Apacheborys\KeycloakBridgeCore\Events\JobRunner;
use Apacheborys\KeycloakBridgeCore\Events\JobStatusStoreInterface;
use Apacheborys\Yii3KeycloakBridge\Console;
use Apacheborys\Yii3KeycloakBridge\Events\YiiMutexJobLock;
use Apacheborys\Yii3KeycloakBridge\Tests\Support\App;
use Apacheborys\Yii3KeycloakBridge\Tests\Support\FakeKeycloak;
use Apacheborys\Yii3KeycloakBridge\Tests\Support\InMemoryMutexFactory;
use DateTimeImmutable;
use Override;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Symfony\Component\Console\Tester\CommandTester;
use Yiisoft\Mutex\File\FileMutexFactory;
use Yiisoft\Mutex\MutexFactoryInterface;

/**
 * The catch-up and the reconcile on a schedule (keycloak-cluster TDD-007), as in the Laravel bridge: one run per
 * realm under the app's yiisoft/mutex, the last run kept for keycloak:events:status.
 */
final class JobsTest extends TestCase
{
    private const string CATCH_UP_LOCK = 'keycloak_bridge.lock.catch-up.';
    private const string RECONCILE_LOCK = 'keycloak_bridge.lock.reconcile.';

    private InMemoryMutexFactory $mutexes;

    #[Override]
    protected function setUp(): void
    {
        $this->mutexes = new InMemoryMutexFactory();
    }

    public function testACatchUpIsRecordedAndTheStatusSaysSo(): void
    {
        $app = $this->app();
        $this->storedEvents($app);
        $container = $app->container();

        $never = self::runCommand($container, Console\EventsStatusCommand::class);
        self::assertSame(1, $never->getStatusCode());
        self::assertStringContainsString('catch-up, realm users: no successful run recorded.', $never->getDisplay());
        self::assertStringContainsString('STALE: no run succeeded within 30m.', $never->getDisplay());

        $run = self::runCommand($container, Console\EventsCatchUpCommand::class, ['--from-start' => true]);
        self::assertSame(0, $run->getStatusCode());
        self::assertStringNotContainsString('WARNING', $run->getDisplay());
        self::assertSame([self::CATCH_UP_LOCK . hash('sha256', 'users')], $this->mutexes->created);
        self::assertSame([], $this->mutexes->held, 'released');

        $ok = self::runCommand($container, Console\EventsStatusCommand::class);
        self::assertSame(0, $ok->getStatusCode());
        self::assertStringContainsString('(dispatched 1, duplicates 0, pages 1).', $ok->getDisplay());
        self::assertStringContainsString('OK: a run succeeded within 30m.', $ok->getDisplay());

        $reconcile = self::runCommand($container, Console\EventsStatusCommand::class, ['--job' => 'reconcile']);
        self::assertSame(1, $reconcile->getStatusCode());
        self::assertStringContainsString('reconcile, realm users: no successful run', $reconcile->getDisplay());
    }

    public function testAFailedStartIsRecordedAsAFailure(): void
    {
        $container = $this->app()->container();

        self::assertSame(1, self::runCommand($container, Console\EventsCatchUpCommand::class)->getStatusCode());

        $status = self::runCommand($container, Console\EventsStatusCommand::class);
        self::assertSame(1, $status->getStatusCode());
        self::assertStringContainsString('Last failure ', $status->getDisplay());
        self::assertStringContainsString(
            'NoStartingPoint: No cursor is stored for realm users.',
            $status->getDisplay(),
        );
    }

    public function testASecondRunWhileTheFirstHoldsTheLockIsSkipped(): void
    {
        $app = $this->app();
        $this->storedEvents($app);
        $this->mutexes->held[self::CATCH_UP_LOCK . hash('sha256', 'users')] = true;

        $run = self::runCommand($app->container(), Console\EventsCatchUpCommand::class, ['--from-start' => true]);

        self::assertSame(0, $run->getStatusCode());
        self::assertStringContainsString('Realm users: another run holds the lock; skipped.', $run->getDisplay());
        self::assertStringNotContainsString('dispatched', $run->getDisplay());
        self::assertCount(0, $app->dispatcher->getEvents());
        self::assertSame([], $app->keycloak->requests, 'Keycloak was not asked');
    }

    public function testTheReconcileTakesItsOwnLockAndIsRecorded(): void
    {
        $app = $this->app();
        $app->keycloak->onJson('GET', '/admin/realms/users/users', []);
        $container = $app->container();
        $this->mutexes->held[self::CATCH_UP_LOCK . hash('sha256', 'users')] = true;

        $run = self::runCommand($container, Console\EventsReconcileCommand::class);
        self::assertStringContainsString('Realm users: 0 users reconciled', $run->getDisplay());
        $status = self::runCommand(
            $container,
            Console\EventsStatusCommand::class,
            ['--job' => 'reconcile', '--max-age' => '1h'],
        );
        self::assertSame(0, $status->getStatusCode());
        self::assertStringContainsString('(reconciled 0, missing 0).', $status->getDisplay());
        self::assertStringContainsString('OK: a run succeeded within 1h.', $status->getDisplay());

        $this->mutexes->held[self::RECONCILE_LOCK . hash('sha256', 'users')] = true;
        $busy = self::runCommand($container, Console\EventsReconcileCommand::class);
        self::assertSame(0, $busy->getStatusCode());
        self::assertStringContainsString('Realm users: another run holds the lock; skipped.', $busy->getDisplay());
    }

    public function testTheRunnerUsesTheLockTheAppBinds(): void
    {
        $lock = new class implements JobLockInterface {
            public int $calls = 0;

            #[Override]
            public function acquire(string $name, int $ttlSeconds): ?JobLeaseInterface
            {
                ++$this->calls;

                return null;
            }
        };
        $app = new App(definitions: [
            JobLockInterface::class => $lock,
            MutexFactoryInterface::class => $this->mutexes,
        ]);

        $run = self::runCommand($app->container(), Console\EventsReconcileCommand::class);

        self::assertStringContainsString('another run holds the lock', $run->getDisplay());
        self::assertSame(1, $lock->calls);
        self::assertSame([], $this->mutexes->created, 'the bound lock wins over the mutex');
    }

    public function testWarnsWithoutAMutex(): void
    {
        $app = new App(
            ['events' => ['catch_up' => ['enabled' => true, 'client_id' => 'reader', 'client_secret' => 's']]],
        );
        $app->keycloak->onJson('GET', '/admin/realms/users/users', []);
        $app->keycloak->onJson('GET', '/admin/realms/users/events', []);
        $app->keycloak->onJson('GET', '/admin/realms/users/admin-events', []);
        $container = $app->container();

        $runner = $container->get(JobRunner::class);
        self::assertInstanceOf(JobRunner::class, $runner);
        self::assertFalse($runner->hasLock());
        $reconcile = self::runCommand($container, Console\EventsReconcileCommand::class);
        self::assertSame(0, $reconcile->getStatusCode());
        self::assertStringContainsString(
            'WARNING No lock is configured: overlapping runs of reconcile are not kept apart.',
            $reconcile->getDisplay(),
        );
        self::assertStringContainsString(
            'WARNING No lock is configured: overlapping runs of catch-up are not kept apart.',
            self::runCommand($container, Console\EventsCatchUpCommand::class, ['--since' => 'now'])->getDisplay(),
        );
        self::assertStringContainsString(
            'WARNING no ' . MutexFactoryInterface::class . ' is bound: No lock is configured: overlapping runs of '
            . 'keycloak:events:catch-up and keycloak:events:reconcile are not kept apart.',
            self::runCommand($container, Console\CheckCommand::class)->getDisplay(),
        );
    }

    public function testTheStatusChecksItsOptions(): void
    {
        $container = $this->app()->container();

        $job = self::runCommand($container, Console\EventsStatusCommand::class, ['--job' => 'refresh']);
        self::assertSame(2, $job->getStatusCode());
        self::assertStringContainsString('ERROR  --job must be catch-up or reconcile.', $job->getDisplay());
        $age = self::runCommand($container, Console\EventsStatusCommand::class, ['--max-age' => 'soon']);
        self::assertSame(2, $age->getStatusCode());
        self::assertStringContainsString(
            '--max-age: "soon" is not a duration such as 90s, 30m, 2h or 7d.',
            $age->getDisplay(),
        );
        $realm = self::runCommand($container, Console\EventsStatusCommand::class, ['--realm' => '']);
        self::assertSame(2, $realm->getStatusCode());
        self::assertStringContainsString('ERROR  --realm must be a name.', $realm->getDisplay());
    }

    public function testTheStatusReadsTheRequestedRealmAndDefaultsToTheJobsRealm(): void
    {
        $app = new App(
            ['events' => ['catch_up' => ['realm' => 'events-realm'], 'reconcile' => ['realm' => 'users-realm']]],
            [MutexFactoryInterface::class => $this->mutexes],
        );
        $container = $app->container();
        $store = $container->get(JobStatusStoreInterface::class);
        self::assertInstanceOf(JobStatusStoreInterface::class, $store);
        $store->recordSuccess('catch-up', 'other', new DateTimeImmutable('-5 minutes'), ['pages' => 3]);

        $other = self::runCommand(
            $container,
            Console\EventsStatusCommand::class,
            ['--realm' => 'other', '--max-age' => '600'],
        );
        self::assertSame(0, $other->getStatusCode());
        self::assertStringContainsString('catch-up, realm other: last success ', $other->getDisplay());
        self::assertStringContainsString('(pages 3).', $other->getDisplay());
        self::assertSame(
            1,
            self::runCommand(
                $container,
                Console\EventsStatusCommand::class,
                ['--realm' => 'other', '--max-age' => '1m'],
            )->getStatusCode(),
        );
        self::assertStringContainsString(
            'catch-up, realm events-realm:',
            self::runCommand($container, Console\EventsStatusCommand::class)->getDisplay(),
        );
        self::assertStringContainsString(
            'reconcile, realm users-realm:',
            self::runCommand($container, Console\EventsStatusCommand::class, ['--job' => 'reconcile'])->getDisplay(),
        );
    }

    public function testAKeycloakWithoutTheFeedIsRecordedAsAFailure(): void
    {
        $app = $this->app();
        // Newest first, as Keycloak 26.0 answers: the feed refuses it.
        $app->keycloak->onJson('GET', '/admin/realms/users/events', [
            ['id' => 'b', 'time' => 1_766_000_002_000, 'type' => 'VERIFY_EMAIL', 'userId' => 'u-1'],
            ['id' => 'a', 'time' => 1_766_000_001_000, 'type' => 'VERIFY_EMAIL', 'userId' => 'u-1'],
        ]);
        $app->keycloak->onJson('GET', '/admin/realms/users/admin-events', []);
        $container = $app->container();

        $run = self::runCommand($container, Console\EventsCatchUpCommand::class, ['--from-start' => true]);
        self::assertSame(1, $run->getStatusCode());
        self::assertStringContainsString(
            'Use the full reconcile instead. Run keycloak:events:reconcile instead.',
            $run->getDisplay(),
        );
        self::assertStringContainsString(
            'EventFeedUnsupportedException',
            self::runCommand($container, Console\EventsStatusCommand::class)->getDisplay(),
        );
    }

    public function testTheFileMutexLocksAndTheLeaseReleases(): void
    {
        $lock = new YiiMutexJobLock(new FileMutexFactory(sys_get_temp_dir() . '/yii3-keycloak-bridge-test'));

        $lease = $lock->acquire('job-' . bin2hex(random_bytes(4)), 900);
        self::assertInstanceOf(JobLeaseInterface::class, $lease);
        $lease->release();

        $again = $lock->acquire('job-again', 900);
        self::assertNotNull($again);
        $again->release();
    }

    public function testTheMutexLeaseReleasesOnlyItsOwnMutex(): void
    {
        $lock = new YiiMutexJobLock($this->mutexes);

        $first = $lock->acquire('job', 900);
        self::assertNotNull($first);
        self::assertNull($lock->acquire('job', 900), 'held');
        $first->release();
        self::assertSame([], $this->mutexes->held);
        self::assertNotNull($lock->acquire('job', 900), 'released');
    }

    private function app(): App
    {
        return new App(
            ['events' => ['catch_up' => ['enabled' => true, 'client_id' => 'reader', 'client_secret' => 's']]],
            [MutexFactoryInterface::class => $this->mutexes],
        );
    }

    private function storedEvents(App $app): void
    {
        $app->keycloak->on('GET', '/admin/realms/users/events', static fn(): ResponseInterface => FakeKeycloak::json([
            ['id' => 'stored-1', 'time' => 1_766_000_000_000, 'type' => 'VERIFY_EMAIL', 'userId' => 'u-9'],
        ]));
        $app->keycloak->onJson('GET', '/admin/realms/users/admin-events', []);
    }

    /**
     * @param class-string<Console\KeycloakCommand> $class
     * @param array<string, mixed> $input
     */
    private static function runCommand(ContainerInterface $container, string $class, array $input = []): CommandTester
    {
        $tester = new CommandTester(new $class($container));
        $tester->execute($input);

        return $tester;
    }
}
