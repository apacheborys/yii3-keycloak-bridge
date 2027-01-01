<?php

declare(strict_types=1);

namespace Apacheborys\Yii3KeycloakBridge\Tests\Integration;

use Apacheborys\KeycloakBridgeCore\Events\JobLeaseInterface;
use Apacheborys\KeycloakBridgeCore\Events\JobLockInterface;
use Apacheborys\KeycloakBridgeCore\Migration\LocalPasswordHashesInterface;
use Apacheborys\KeycloakBridgeCore\Migration\MigrationUserSourceInterface;
use Apacheborys\KeycloakBridgeCore\Migration\PasswordForward;
use Apacheborys\KeycloakBridgeCore\Migration\PasswordForwarder;
use Apacheborys\KeycloakBridgeCore\Migration\PasswordSealer;
use Apacheborys\KeycloakPhpClient\Event\EventOrigin;
use Apacheborys\KeycloakPhpClient\Event\EventOriginKind;
use Apacheborys\KeycloakPhpClient\Event\UserPasswordChanged;
use Apacheborys\Yii3KeycloakBridge\Console;
use Apacheborys\Yii3KeycloakBridge\Migration\DropLocalHashListener;
use Apacheborys\Yii3KeycloakBridge\Migration\MigrationSettings;
use Apacheborys\Yii3KeycloakBridge\Migration\PdoPasswordForwardStore;
use Apacheborys\Yii3KeycloakBridge\Settings;
use Apacheborys\Yii3KeycloakBridge\Tests\Support\AdminUser;
use Apacheborys\Yii3KeycloakBridge\Tests\Support\App;
use Apacheborys\Yii3KeycloakBridge\Tests\Support\AppUser;
use Apacheborys\Yii3KeycloakBridge\Tests\Support\FakeKeycloak;
use Apacheborys\Yii3KeycloakBridge\Tests\Support\FakeKeycloakUsers;
use Apacheborys\Yii3KeycloakBridge\Tests\Support\InMemoryMigrationSource;
use DateTimeImmutable;
use GuzzleHttp\Psr7\Response;
use InvalidArgumentException;
use Override;
use PDO;
use Pdo\Sqlite;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use Stringable;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * The migration commands, the forward table and the listener of ADR 0020 in a Yii3 app (keycloak-cluster TDD-010),
 * against the fake Keycloak, with the app's users in memory and the forward table in SQLite.
 */
final class MigrationTest extends TestCase
{
    private const string KEYCLOAK_ID = '00000000-0000-4000-8000-000000000001';

    private const string SECRET = 'a-secret-of-at-least-16-bytes';

    private static ?string $hash = null;

    public function testMigratesLinksAndRefusesThroughTheAppsSource(): void
    {
        $source = new InMemoryMigrationSource([
            new AppUser('1', self::hash()),
            new AppUser('2', md5('legacy')),
            new AppUser('3', self::hash()),
        ]);
        [$app, $users] = self::app($source);
        $linked = $users->add('yii3.3', 'user-3@app.test');
        $report = tempnam(sys_get_temp_dir(), 'migration') . '.jsonl';

        $tester = self::runOn($app, Console\UsersMigrateCommand::class, ['--report' => $report]);

        self::assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringContainsString(AppUser::class . ":\n", $tester->getDisplay());
        self::assertStringContainsString('  3 of 3 users', $tester->getDisplay());
        self::assertStringContainsString('  created 1, created-password-to-set 1, linked 1', $tester->getDisplay());
        self::assertSame($linked, $source->users[2]->keycloakId);
        self::assertSame($users->idOf('user-1@app.test'), $source->users[0]->keycloakId);
        self::assertSame(['UPDATE_PASSWORD'], $users->bodyOf('user-2@app.test')['requiredActions'] ?? null);
        $lines = (string) file_get_contents($report);
        self::assertStringContainsString('the password hash is not bcrypt or argon2', $lines);
        unlink($report);

        $verify = self::runOn($app, Console\UsersMigrateCommand::class, ['--verify' => true, '--batch' => '1']);
        self::assertStringContainsString('skipped 3', $verify->getDisplay());
    }

    public function testRefusesWithoutHashADryRunAndALimit(): void
    {
        $source = new InMemoryMigrationSource([new AppUser('1', md5('legacy')), new AppUser('2', self::hash())]);
        [$app, $users] = self::app($source);

        $refused = self::runOn(
            $app,
            Console\UsersMigrateCommand::class,
            ['--refuse-without-hash' => true, '--limit' => '1'],
        );
        self::assertStringContainsString('  refused 1', $refused->getDisplay());
        self::assertSame(0, $users->posts());

        $dry = self::runOn(
            $app,
            Console\UsersMigrateCommand::class,
            ['--dry-run' => true, '--after' => '1', '--class' => [AppUser::class]],
        );
        self::assertStringContainsString(AppUser::class . ' (dry run):', $dry->getDisplay());
        self::assertStringContainsString('  would-create 1', $dry->getDisplay());
        self::assertSame(0, $users->posts());
    }

    public function testAFailedUserFailsTheRun(): void
    {
        [$app, $users] = self::app(new InMemoryMigrationSource([new AppUser('1', self::hash())]));
        $users->refuse['user-1@app.test'] = 403;

        $tester = self::runOn($app, Console\UsersMigrateCommand::class, ['--after' => '']);

        self::assertSame(1, $tester->getStatusCode());
        self::assertStringContainsString('failed 1', $tester->getDisplay());
    }

    public function testAnotherMigrationHoldingTheLockIsReported(): void
    {
        [$app] = self::app(new InMemoryMigrationSource([new AppUser('1', self::hash())]), [
            PDO::class => self::pdo(),
            JobLockInterface::class => new class implements JobLockInterface {
                #[Override]
                public function acquire(string $name, int $ttlSeconds): ?JobLeaseInterface
                {
                    return null;
                }
            },
        ]);

        $migrate = self::runOn($app, Console\UsersMigrateCommand::class);
        self::assertSame(1, $migrate->getStatusCode());
        self::assertStringContainsString(
            '  Another migration of the class is running: skipped.',
            $migrate->getDisplay(),
        );
        self::assertStringNotContainsString('No lock is configured', $migrate->getDisplay());

        $forward = self::runOn($app, Console\PasswordsForwardCommand::class);
        self::assertSame(0, $forward->getStatusCode());
        self::assertSame("Another run holds the lock; skipped.\n", $forward->getDisplay());
    }

    public function testTakesEveryConfiguredClassOrTheAskedOnes(): void
    {
        $source = new InMemoryMigrationSource([new AppUser('1', self::hash()), new AdminUser('2', self::hash())]);
        $entity = [
            'realm' => FakeKeycloak::REALM,
            'attributes_map' => [['property' => 'id', 'attribute_name' => 'external_user_id']],
        ];
        $entities = ['user_entities' => [AppUser::class => $entity, AdminUser::class => $entity]];
        [$app] = self::app($source, replace: $entities);

        $all = self::runOn($app, Console\UsersMigrateCommand::class, ['--dry-run' => true])->getDisplay();
        $admins = self::runOn(
            $app,
            Console\UsersMigrateCommand::class,
            ['--dry-run' => true, '--class' => [AdminUser::class]],
        )->getDisplay();

        self::assertStringContainsString(AppUser::class . ' (dry run):', $all);
        self::assertStringContainsString(AdminUser::class . ' (dry run):', $all);
        self::assertStringNotContainsString(AppUser::class . ' (dry run):', $admins);
        self::assertStringContainsString(AdminUser::class . " (dry run):\n", $admins);

        [$busy] = self::app($source, [
            JobLockInterface::class => new class implements JobLockInterface {
                #[Override]
                public function acquire(string $name, int $ttlSeconds): ?JobLeaseInterface
                {
                    return null;
                }
            },
        ], replace: $entities);
        $skipped = self::runOn($busy, Console\UsersMigrateCommand::class)->getDisplay();
        self::assertSame(2, substr_count($skipped, 'Another migration of the class is running: skipped.'));

        $preflight = self::runOn($app, Console\MigrationPreflightCommand::class, ['--class' => [AdminUser::class]]);
        self::assertStringStartsWith(AdminUser::class . ":\n", $preflight->getDisplay());
        $report = self::runOn($app, Console\UsersLegacyReportCommand::class, ['--class' => [AdminUser::class]]);
        self::assertStringStartsWith(AdminUser::class . ":\n", $report->getDisplay());
    }

    public function testAnUnreadableForwardIsDroppedWithAWarning(): void
    {
        $logger = new class extends AbstractLogger {
            /** @var list<string> */
            public array $lines = [];

            #[Override]
            public function log($level, string|Stringable $message, array $context = []): void
            {
                $id = $context['id'] ?? null;
                $this->lines[] = (is_string($level) ? $level : '') . ' '
                    . strtr((string) $message, ['{id}' => is_string($id) ? $id : '']);
            }
        };
        $pdo = self::pdo();
        new PdoPasswordForwardStore($pdo, new PasswordSealer(str_repeat('x', 32)))
            ->add(self::forward('old', '1', '2027-01-01 09:00:00'));
        [$app] = self::app(new InMemoryMigrationSource(), [PDO::class => $pdo, LoggerInterface::class => $logger]);

        $tester = self::runOn($app, Console\PasswordsForwardCommand::class);

        self::assertStringEndsWith(
            "sent 0, gone 0, rejected 0, retrying 0, given_up 0, superseded 0\n",
            $tester->getDisplay(),
        );
        self::assertContains(
            'warning Keycloak password forward old cannot be opened (the secret changed?): it is deleted unsent.',
            $logger->lines,
        );
        self::assertSame([], self::rows($pdo));
    }

    public function testTheCommandsWarnWithoutALock(): void
    {
        [$app] = self::app(new InMemoryMigrationSource(), [PDO::class => self::pdo()]);

        self::assertStringContainsString(
            'WARNING No lock is configured: overlapping runs of migration are not kept apart.',
            self::runOn($app, Console\UsersMigrateCommand::class)->getDisplay(),
        );
        self::assertStringContainsString(
            'WARNING No lock is configured: overlapping runs of password-forward are not kept apart.',
            self::runOn($app, Console\PasswordsForwardCommand::class)->getDisplay(),
        );
    }

    public function testTheCommandsNeedTheAppsSourceAndRefuseWrongOptions(): void
    {
        $bare = new App()->container();
        foreach ([
            Console\UsersMigrateCommand::class,
            Console\MigrationPreflightCommand::class,
            Console\UsersLegacyReportCommand::class,
        ] as $class) {
            $tester = self::runOn($bare, $class);
            self::assertSame(1, $tester->getStatusCode(), $class);
            self::assertStringContainsString(
                'ERROR  No user source: bind ' . MigrationUserSourceInterface::class
                . ' to the class that reads and marks your users.',
                $tester->getDisplay(),
            );
        }

        [$app] = self::app(new InMemoryMigrationSource());
        $cases = [
            [Console\UsersMigrateCommand::class, ['--batch' => '0'], '--batch must be a positive whole number.'],
            [Console\UsersMigrateCommand::class, ['--batch' => '1001'], 'The batch must be from 1 to 1000.'],
            [Console\UsersMigrateCommand::class, ['--limit' => "1\n"], '--limit must be a positive whole number.'],
            [Console\UsersMigrateCommand::class, ['--concurrency' => '2'], '--concurrency: only 1. More needs an '
                . 'asynchronous HTTP client, which the Keycloak client does not use yet.'],
            [Console\UsersMigrateCommand::class, ['--class' => ['App\\Other']], 'Not configured in user_entities: '
                . 'App\\Other. Configured: ' . AppUser::class . '.'],
            [Console\MigrationPreflightCommand::class, ['--batch' => 'x'], '--batch must be a positive whole number.'],
            [Console\UsersLegacyReportCommand::class, ['--batch' => '-1'], '--batch must be a positive whole number.'],
            [Console\PasswordsForwardCommand::class, ['--limit' => '0'], '--limit must be a positive whole number.'],
        ];
        foreach ($cases as [$class, $input, $message]) {
            $tester = self::runOn($app, $class, $input);
            self::assertSame(2, $tester->getStatusCode(), $message);
            self::assertStringContainsString('ERROR  ' . $message, $tester->getDisplay());
        }

        $unwritable = self::runOn($app, Console\UsersMigrateCommand::class, ['--report' => '/nonexistent/r.csv']);
        self::assertSame(1, $unwritable->getStatusCode());
        self::assertStringContainsString('--report: /nonexistent/r.csv cannot be written.', $unwritable->getDisplay());

        [$empty] = self::app(new InMemoryMigrationSource(), replace: ['user_entities' => []]);
        self::assertStringContainsString(
            'user_entities configures no class.',
            self::runOn($empty, Console\UsersMigrateCommand::class)->getDisplay(),
        );
    }

    public function testThePreflightAndTheLegacyReport(): void
    {
        $user = new AppUser('1', self::hash());
        $source = new InMemoryMigrationSource([$user, new AppUser('2', self::hash())]);
        [$app, $users, $keycloak] = self::app($source);
        $keycloak->onJson(
            'GET',
            '/admin/realms/users/users/profile',
            ['attributes' => [['name' => 'external_user_id']]],
        );

        $preflight = self::runOn($app, Console\MigrationPreflightCommand::class, ['--batch' => '5000']);
        self::assertSame(0, $preflight->getStatusCode(), $preflight->getDisplay());
        self::assertStringContainsString(
            '  [ok] local-id-attribute: external_user_id is declared',
            $preflight->getDisplay(),
        );
        self::assertStringContainsString('  [ok] dry-run: first batch: would-create 2', $preflight->getDisplay());
        self::assertStringContainsString(
            "Check by hand: the legacy-hash provider and its self-test, and the realm's duplicate emails and "
            . 'brute-force settings.',
            $preflight->getDisplay(),
        );
        self::assertSame(0, $users->posts());

        $user->keycloakId = $users->add('yii3.1', 'user-1@app.test');
        $users->algorithms[$user->keycloakId] = 'php-bcrypt';
        $report = self::runOn($app, Console\UsersLegacyReportCommand::class, ['--list' => true]);
        self::assertSame(1, $report->getStatusCode());
        self::assertStringContainsString('  1 ' . $user->keycloakId . ' php-bcrypt', $report->getDisplay());
        self::assertStringContainsString(
            '  users 1, done 0, legacy 1, without_password 0, missing 0, failed 0',
            $report->getDisplay(),
        );
        self::assertStringContainsString('  php-bcrypt: 1', $report->getDisplay());

        $users->algorithms[$user->keycloakId] = 'argon2';
        self::assertSame(0, self::runOn($app, Console\UsersLegacyReportCommand::class)->getStatusCode());

        $failing = self::runOn($app, Console\MigrationPreflightCommand::class, ['--class' => [AppUser::class]]);
        $keycloak->onJson('GET', '/admin/realms/users/users/profile', ['attributes' => []]);
        $failing = self::runOn($app, Console\MigrationPreflightCommand::class);
        self::assertSame(1, $failing->getStatusCode());
    }

    public function testTheAppsChangeIsSealedInTheTableAndSent(): void
    {
        $pdo = self::pdo();
        [$app, , $keycloak] = self::app(new InMemoryMigrationSource(), [PDO::class => $pdo]);
        $sent = [];
        $keycloak->on(
            'PUT',
            '/admin/realms/users/users/' . self::KEYCLOAK_ID . '/reset-password',
            static function (RequestInterface $request) use (&$sent): Response {
                $sent[] = (string) $request->getBody();

                return new Response(204);
            },
        );
        $user = new AppUser('1');
        $user->keycloakId = self::KEYCLOAK_ID;

        $forwarder = $app->get(PasswordForwarder::class);
        self::assertInstanceOf(PasswordForwarder::class, $forwarder);
        $pdo->beginTransaction();
        $forwarder->forward($user, 'first-new-password');
        $forwarder->forward($user, 'second-new-password');
        $pdo->commit();

        $rows = self::rows($pdo);
        self::assertCount(1, $rows, 'the newer password replaces the older one');
        $sealed = $rows[0]['password'] ?? null;
        self::assertIsString($sealed);
        self::assertSame('second-new-password', new PasswordSealer(self::SECRET)->open($sealed));

        $tester = self::runOn($app, Console\PasswordsForwardCommand::class);
        self::assertSame(0, $tester->getStatusCode());
        self::assertStringEndsWith(
            "\nsent 1, gone 0, rejected 0, retrying 0, given_up 0, superseded 0\n",
            $tester->getDisplay(),
        );
        self::assertStringContainsString('"value":"second-new-password"', $sent[0] ?? '');

        $forwarder->forward($user, 'third-new-password');
        $keycloak->failWith('PUT', '/admin/realms/users/users/' . self::KEYCLOAK_ID . '/reset-password', 403);
        self::assertSame(1, self::runOn($app, Console\PasswordsForwardCommand::class)->getStatusCode());
    }

    public function testTheStoreGivesTheOldestFirstAndDropsWhatItCannotOpen(): void
    {
        $pdo = self::pdo();
        $store = new PdoPasswordForwardStore($pdo, new PasswordSealer(self::SECRET));
        $store->add(self::forward('b', '2', '2027-01-01 10:00:00.000002'));
        $store->add(self::forward('a', '3', '2027-01-01 10:00:00.000002'));
        $store->add(self::forward('c', '4', '2027-01-01 10:00:00.000001'));
        new PdoPasswordForwardStore($pdo, new PasswordSealer(str_repeat('x', 32)))
            ->add(self::forward('d', '5', '2027-01-01 09:00:00'));
        $store->attemptFailed('a', 3);

        $due = [...$store->due(4)];

        self::assertSame(['c', 'a', 'b'], array_map(static fn(PasswordForward $f): string => $f->id, $due));
        self::assertSame(3, $due[1]->attempts);
        self::assertSame('00000000-0000-4000-8000-000000000003', $due[1]->keycloakId);
        self::assertSame('users', $due[1]->realm);
        self::assertSame('password-a', $due[1]->plainPassword);
        self::assertEquals(new DateTimeImmutable('2027-01-01 10:00:00.000002'), $due[1]->createdAt);
        self::assertCount(3, self::rows($pdo));
        self::assertCount(2, [...$store->due(2)]);
        $store->remove('a');
        self::assertSame(['c', 'b'], array_map(static fn(PasswordForward $f): string => $f->id, [...$store->due(10)]));
    }

    public function testTheStoreRetriesAWriteThatLostARaceAndRefusesABadTable(): void
    {
        $pdo = self::pdo();
        // The first insert of a user finds a row another request wrote after this delete; the retry does not.
        $fired = 0;
        self::assertInstanceOf(Sqlite::class, $pdo);
        $pdo->createFunction('race', static function () use (&$fired): int {
            return ++$fired;
        }, 0);
        $pdo->exec("CREATE TRIGGER race BEFORE INSERT ON keycloak_password_forwards WHEN NEW.id = 'mine' "
            . "AND race() = 1 BEGIN INSERT INTO keycloak_password_forwards VALUES ('theirs', 'users', "
            . "NEW.keycloak_id, 'x', '2027-01-01 00:00:00.000000', 0); END");
        $store = new PdoPasswordForwardStore($pdo, new PasswordSealer(self::SECRET));

        $store->add(self::forward('mine', '1', '2027-01-01 10:00:00'));

        self::assertSame(['mine'], array_column(self::rows($pdo), 'id'));

        foreach ([
            static fn(): array => PdoPasswordForwardStore::schema('forwards; DROP'),
            static fn(): PdoPasswordForwardStore => new PdoPasswordForwardStore(
                $pdo,
                new PasswordSealer(self::SECRET),
                'forwards; DROP',
            ),
        ] as $build) {
            try {
                $build();
                self::fail('A table name that is not an identifier was taken.');
            } catch (InvalidArgumentException $e) {
                self::assertSame(
                    'The forward table name "forwards; DROP" is not a plain identifier.',
                    $e->getMessage(),
                );
            }
        }

        $custom = self::pdo();
        foreach (PdoPasswordForwardStore::schema('my_forwards') as $statement) {
            $custom->exec($statement);
        }
        new PdoPasswordForwardStore($custom, new PasswordSealer(self::SECRET), 'my_forwards')
            ->add(self::forward('f', '1', '2027-01-01 10:00:00'));
        $count = $custom->query('SELECT COUNT(*) FROM my_forwards');
        self::assertNotFalse($count);
        self::assertSame('1', $count->fetchColumn());
    }

    public function testTheStoreNeedsASecretAndAPdo(): void
    {
        [$noSecret] = self::app(new InMemoryMigrationSource(), [PDO::class => self::pdo()], ['secret' => 'short']);
        try {
            $noSecret->get(PasswordForwarder::class);
            self::fail('A store without a secret was built.');
        } catch (\Throwable $e) {
            self::assertStringContainsString(
                Settings::PARAMS . '.migration.forward.secret must be at least 16 bytes long.',
                self::reason($e),
            );
        }

        [$noPdo] = self::app(new InMemoryMigrationSource(), ['not-a-pdo' => new \stdClass()], ['pdo' => 'not-a-pdo']);
        try {
            $noPdo->get(PasswordForwarder::class);
            self::fail('A store without a PDO was built.');
        } catch (\Throwable $e) {
            self::assertStringContainsString(
                Settings::PARAMS . '.migration.forward.pdo names "not-a-pdo", which is a stdClass: it must be a PDO.',
                self::reason($e),
            );
        }

        [$sixteen] = self::app(
            new InMemoryMigrationSource(),
            [PDO::class => self::pdo()],
            ['secret' => 'sixteen-bytes-ok'],
        );
        self::assertInstanceOf(PasswordForwarder::class, $sixteen->get(PasswordForwarder::class));
    }

    public function testTheSettings(): void
    {
        $settings = new App()->container()->get(Settings::class);
        self::assertInstanceOf(Settings::class, $settings);
        self::assertEquals(
            new MigrationSettings(7200, PDO::class, 'keycloak_password_forwards', ''),
            $settings->migration,
        );
        self::assertSame(60, new MigrationSettings(60)->lockTtl);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('migration.lock_ttl must be at least 60 seconds.');
        new MigrationSettings(59);
    }

    public function testAKeycloakPasswordChangeEmptiesTheLocalHash(): void
    {
        $user = new AppUser('1', self::hash());
        $user->keycloakId = self::KEYCLOAK_ID;
        $source = new InMemoryMigrationSource([$user]);
        [$app] = self::app($source, [LocalPasswordHashesInterface::class => $source]);

        new DropLocalHashListener($app)(self::passwordChanged(self::KEYCLOAK_ID));

        self::assertSame(['1' => ''], $source->hashes);
        $events = require __DIR__ . '/../../config/events.php';
        self::assertSame([UserPasswordChanged::class => [[DropLocalHashListener::class, '__invoke']]], $events);

        // Without the app's hashes it does nothing.
        new DropLocalHashListener(new App()->container())(self::passwordChanged(self::KEYCLOAK_ID));
    }

    /**
     * @param array<string, mixed> $definitions
     * @param array<string, mixed> $forward
     * @param array<string, mixed> $replace
     *
     * @return array{ContainerInterface, FakeKeycloakUsers, FakeKeycloak}
     */
    private static function app(
        InMemoryMigrationSource $source,
        array $definitions = [],
        array $forward = [],
        array $replace = [],
    ): array {
        $app = new App(
            ['migration' => ['forward' => ['secret' => self::SECRET, ...$forward]]],
            [MigrationUserSourceInterface::class => $source, ...$definitions],
            $replace,
        );

        return [$app->container(), new FakeKeycloakUsers($app->keycloak), $app->keycloak];
    }

    /**
     * @param class-string<Console\KeycloakCommand> $class
     * @param array<string, mixed> $input
     */
    private static function runOn(ContainerInterface $container, string $class, array $input = []): CommandTester
    {
        $tester = new CommandTester(new $class($container));
        $tester->execute($input);

        return $tester;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function rows(PDO $pdo): array
    {
        $statement = $pdo->query('SELECT * FROM keycloak_password_forwards ORDER BY id');
        self::assertNotFalse($statement);
        /** @var list<array<string, mixed>> $rows */
        $rows = $statement->fetchAll(PDO::FETCH_ASSOC);

        return $rows;
    }

    private static function pdo(): Sqlite
    {
        // Every value as text, as some drivers fetch them.
        $pdo = new Sqlite('sqlite::memory:', options: [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_STRINGIFY_FETCHES => true,
        ]);
        foreach (PdoPasswordForwardStore::schema() as $statement) {
            $pdo->exec($statement);
        }

        return $pdo;
    }

    private static function forward(string $id, string $user, string $createdAt): PasswordForward
    {
        return new PasswordForward(
            $id,
            'users',
            sprintf('00000000-0000-4000-8000-%012d', (int) $user),
            'password-' . $id,
            new DateTimeImmutable($createdAt),
        );
    }

    private static function passwordChanged(string $keycloakId): UserPasswordChanged
    {
        return new UserPasswordChanged(
            'event-1',
            FakeKeycloak::REALM,
            new DateTimeImmutable(),
            $keycloakId,
            new EventOrigin(EventOriginKind::User, 'UPDATE_PASSWORD'),
        );
    }

    private static function reason(\Throwable $e): string
    {
        while ($e->getPrevious() !== null) {
            $e = $e->getPrevious();
        }

        return $e->getMessage();
    }

    private static function hash(): string
    {
        return self::$hash ??= password_hash('secret', PASSWORD_BCRYPT, ['cost' => 4]);
    }
}
