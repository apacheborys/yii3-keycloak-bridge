<?php

declare(strict_types=1);

namespace Apacheborys\Yii3KeycloakBridge\Tests\Integration;

use Apacheborys\KeycloakBridgeCore\Assembly\BridgeServices;
use Apacheborys\KeycloakBridgeCore\Bootstrap\KeycloakBootstrapper;
use Apacheborys\KeycloakBridgeCore\Events\CatchUpCursorStoreInterface;
use Apacheborys\KeycloakBridgeCore\Events\LocalUserIteratorInterface;
use Apacheborys\KeycloakPhpClient\DTO\Request\Realm\UserProfile\EnsureUserIdentifierAttributeDto;
use Apacheborys\KeycloakPhpClient\Event\EventFeedCursor;
use Apacheborys\KeycloakPhpClient\Service\KeycloakUserIdentifierAttributeServiceInterface;
use Apacheborys\Yii3KeycloakBridge\Console;
use Apacheborys\Yii3KeycloakBridge\Console\KeycloakCommand;
use Apacheborys\Yii3KeycloakBridge\Export\ExportableUserSourceInterface;
use Apacheborys\Yii3KeycloakBridge\Tests\Support\App;
use Apacheborys\Yii3KeycloakBridge\Tests\Support\AppUser;
use Apacheborys\Yii3KeycloakBridge\Tests\Support\FakeKeycloak;
use Apacheborys\Yii3KeycloakBridge\Tests\Support\InMemoryUserSource;
use ArrayObject;
use Nyholm\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\SimpleCache\CacheInterface;
use RuntimeException;
use Symfony\Component\Console\Tester\CommandTester;
use Yiisoft\Cache\ArrayCache;
use Yiisoft\Mutex\File\FileMutexFactory;
use Yiisoft\Mutex\MutexFactoryInterface;

/**
 * The seven commands on a container built from the package's definitions (TDD-006 §4.4.4), with the Laravel
 * bridge's output and exit codes.
 */
final class CommandsTest extends TestCase
{
    private const string USERS = '/admin/realms/users/users';

    /**
     * @return iterable<string, array{class-string<KeycloakCommand>}>
     */
    public static function commands(): iterable
    {
        foreach (App::commands() as $name => $class) {
            yield $name => [$class];
        }
    }

    /**
     * @param class-string<KeycloakCommand> $class
     */
    #[DataProvider('commands')]
    public function testEveryCommandIsBuiltWithoutAConfiguration(string $class): void
    {
        $container = new App(['base_url' => '', 'security' => ['user' => 'unknown']])->container();

        $command = new $class($container);

        self::assertNotSame('', $command->getDescription());
    }

    public function testRepeatableOptionsTakeSeveralValues(): void
    {
        $container = new App()->container();

        foreach ([
            [Console\BootstrapCommand::class, 'class'],
            [Console\ExportUsersCommand::class, 'class'],
            [Console\UsersMigrateCommand::class, 'class'],
            [Console\MigrationPreflightCommand::class, 'class'],
            [Console\UsersLegacyReportCommand::class, 'class'],
            [Console\RefreshSigningKeysCommand::class, 'realm'],
        ] as [$class, $option]) {
            $definition = new $class($container)->getDefinition()->getOption($option);
            self::assertTrue($definition->isArray(), $class);
            self::assertTrue($definition->isValueRequired(), $class);
        }
    }

    public function testCheckShowsTheMessageAContainerWrapped(): void
    {
        $app = new App(definitions: [
            BridgeServices::class => static fn(): never => throw new RuntimeException(
                'outer',
                previous: new RuntimeException('inner'),
            ),
        ]);

        self::assertStringContainsString(
            'FAILED configuration: outer',
            self::command($app, Console\CheckCommand::class)->getDisplay(),
        );
    }

    public function testCheckPassesAWorkingConfiguration(): void
    {
        $app = new App(definitions: [
            ExportableUserSourceInterface::class => new InMemoryUserSource([new AppUser()]),
            MutexFactoryInterface::class => new FileMutexFactory(sys_get_temp_dir() . '/yii3-keycloak-bridge-test'),
        ]);

        $tester = self::command($app, Console\CheckCommand::class);

        self::assertSame(0, $tester->getStatusCode());
        self::assertStringContainsString('OK     configuration', $tester->getDisplay());
        self::assertStringContainsString('OK     ' . AppUser::class, $tester->getDisplay());
        self::assertStringContainsString(
            'OK     client credentials (yii3-client in realm users)',
            $tester->getDisplay(),
        );
        self::assertStringNotContainsString('WARNING', $tester->getDisplay());
    }

    public function testCheckSkipsWithoutAUserSourceOrAUser(): void
    {
        $noSource = self::command(new App(), Console\CheckCommand::class);
        self::assertSame(0, $noSource->getStatusCode());
        self::assertStringContainsString(
            'SKIPPED ' . AppUser::class . ': no ExportableUserSourceInterface bound',
            $noSource->getDisplay(),
        );
        $app = new App(definitions: [ExportableUserSourceInterface::class => new InMemoryUserSource()]);
        $noUser = self::command($app, Console\CheckCommand::class);
        self::assertSame(0, $noUser->getStatusCode());
        self::assertStringContainsString(
            'SKIPPED ' . AppUser::class . ': no pending user to read the mapped properties from',
            $noUser->getDisplay(),
        );
    }

    /**
     * The reflection reader checks the property when the configuration is built.
     */
    public function testCheckFindsAMappedPropertyTheUserDoesNotHave(): void
    {
        $app = new App(replace: ['user_entities' => [AppUser::class => ['realm' => 'users', 'attributes_map' => [
            ['property' => 'nickname'],
        ]]]]);

        $tester = self::command($app, Console\CheckCommand::class);

        self::assertSame(1, $tester->getStatusCode());
        self::assertStringContainsString(
            'FAILED configuration: Configured attribute property "nickname" was not found on "' . AppUser::class,
            $tester->getDisplay(),
        );
    }

    public function testCheckReportsAUserWhosePropertyCannotBeRead(): void
    {
        $app = new App(
            replace: ['user_entities' => [AppUser::class => ['realm' => 'users', 'attributes_map' => [
                ['property' => 'keycloakId', 'attribute_name' => 'kc', 'required' => true],
            ]]]],
            definitions: [ExportableUserSourceInterface::class => new InMemoryUserSource([new AppUser()])],
        );

        $tester = self::command($app, Console\CheckCommand::class);

        self::assertSame(1, $tester->getStatusCode());
        self::assertStringContainsString('FAILED ' . AppUser::class . ': ', $tester->getDisplay());
    }

    public function testCheckFindsWrongClientCredentialsAndAnInMemoryCache(): void
    {
        $app = new App(definitions: [CacheInterface::class => new ArrayCache()]);
        $app->keycloak->failWith(
            'POST',
            '/realms/users/protocol/openid-connect/token',
            401,
            '{"error":"unauthorized_client"}',
        );

        $tester = self::command($app, Console\CheckCommand::class);

        self::assertSame(1, $tester->getStatusCode());
        self::assertStringContainsString('FAILED client credentials: ', $tester->getDisplay());
        self::assertStringContainsString(
            'WARNING the cache keeps nothing between processes: signing keys are fetched again on every request and '
            . 'events are not deduplicated. Bind a shared PSR-16 cache.',
            $tester->getDisplay(),
        );
    }

    public function testCheckNamesTheWrongKey(): void
    {
        $tester = self::command(new App(['base_url' => '']), Console\CheckCommand::class);

        self::assertSame(1, $tester->getStatusCode());
        self::assertStringContainsString(
            'FAILED configuration: apacheborys/yii3-keycloak-bridge.base_url must be a non-blank string.',
            $tester->getDisplay(),
        );
    }

    public function testBootstrapsTheConfiguredClasses(): void
    {
        $realms = new ArrayObject();
        $app = self::withAttributeService($realms);

        $tester = self::command(
            $app,
            Console\BootstrapCommand::class,
            ['--class' => [' \\' . AppUser::class . ' ', AppUser::class, '', '  ']],
        );

        self::assertSame(0, $tester->getStatusCode());
        self::assertStringContainsString('OK     ' . AppUser::class, $tester->getDisplay());
        self::assertSame(['users'], $realms->getArrayCopy());
    }

    public function testBootstrapReportsAFailureAndAnUnknownClass(): void
    {
        $app = self::withAttributeService(new ArrayObject(), new RuntimeException('Keycloak said no'));

        $failed = self::command($app, Console\BootstrapCommand::class);
        $unknown = self::command($app, Console\BootstrapCommand::class, ['--class' => ['App\Other']]);
        $empty = self::command(new App(replace: ['user_entities' => []]), Console\BootstrapCommand::class);

        self::assertSame(1, $failed->getStatusCode());
        self::assertStringContainsString('FAILED ' . AppUser::class . ': Keycloak said no', $failed->getDisplay());
        self::assertSame(1, $unknown->getStatusCode());
        self::assertStringContainsString(
            'ERROR  Not configured in user_entities: App\Other. Configured: ' . AppUser::class . '.',
            $unknown->getDisplay(),
        );
        self::assertStringNotContainsString('FAILED', $unknown->getDisplay());
        self::assertSame(1, $empty->getStatusCode());
        self::assertStringContainsString('No user class to bootstrap: user_entities is empty.', $empty->getDisplay());
    }

    public function testRefreshesTheSigningKeysOfTheAllowedRealms(): void
    {
        $second = FakeKeycloak::BASE_URL . '/realms/second';
        $app = new App(
            definitions: [CacheInterface::class => new ArrayCache()],
            replace: ['security' => [
                'allowed_issuers' => [FakeKeycloak::ISSUER, $second],
                'allowed_audiences' => [FakeKeycloak::AUDIENCE],
            ]],
        );
        $app->keycloak->onJson('GET', '/realms/second/.well-known/openid-configuration', [
            'issuer' => $second,
            'jwks_uri' => FakeKeycloak::ISSUER . '/protocol/openid-connect/certs',
        ]);

        $tester = self::command($app, Console\RefreshSigningKeysCommand::class);

        self::assertSame(0, $tester->getStatusCode());
        self::assertStringContainsString(
            'WARNING the cache keeps nothing between processes: this refresh does not reach the web processes. '
            . 'Bind a shared PSR-16 cache (Redis, Memcached, files).',
            $tester->getDisplay(),
        );
        self::assertStringContainsString('OK     users', $tester->getDisplay());
        self::assertStringContainsString('OK     second', $tester->getDisplay());
        self::assertCount(2, $app->keycloak->requestsTo('GET', '/realms/users/protocol/openid-connect/certs'));
        $both = self::command($app, Console\RefreshSigningKeysCommand::class, ['--realm' => ['second', 'users']]);
        self::assertStringContainsString('OK     second', $both->getDisplay());
        self::assertStringContainsString('OK     users', $both->getDisplay());
        self::assertStringNotContainsString(
            'WARNING',
            self::command(new App(), Console\RefreshSigningKeysCommand::class)->getDisplay(),
        );
    }

    public function testARefreshThatFailsExitsWithOneAndARefreshNeedsARealm(): void
    {
        $app = new App();
        $app->keycloak->failWith('GET', '/realms/users/.well-known/openid-configuration', 503);
        $noRealm = new App(['security' => ['allowed_issuers' => ['https://not-keycloak.test/']]]);

        $failed = self::command($app, Console\RefreshSigningKeysCommand::class, ['--realm' => ['users']]);
        $none = self::command($noRealm, Console\RefreshSigningKeysCommand::class);

        self::assertSame(1, $failed->getStatusCode());
        self::assertStringContainsString('FAILED users: ', $failed->getDisplay());
        self::assertSame(1, $none->getStatusCode());
        self::assertStringContainsString('No realm to refresh', $none->getDisplay());
    }

    public function testExportsTheHashesMarksTheUsersAndContinuesOnARerun(): void
    {
        $bcrypt = new AppUser('1', password_hash('one', PASSWORD_BCRYPT));
        $argon = new AppUser('2', password_hash('two', PASSWORD_ARGON2ID));
        $md5 = new AppUser('3', md5('three'));
        $source = new InMemoryUserSource([$bcrypt, $argon, $md5]);
        $app = self::exportApp($source);

        $first = self::command($app, Console\ExportUsersCommand::class);
        $second = self::command($app, Console\ExportUsersCommand::class);

        self::assertSame(1, $first->getStatusCode());
        self::assertStringStartsWith(
            'WARNING keycloak:users:export is deprecated and goes in 0.4: bind MigrationUserSourceInterface and run '
            . "keycloak:users:migrate.\n",
            $first->getDisplay(),
        );
        self::assertStringContainsString('OK     ' . AppUser::class . ' #1', $first->getDisplay());
        self::assertStringContainsString('OK     ' . AppUser::class . ' #2', $first->getDisplay());
        self::assertStringContainsString(
            'REFUSED ' . AppUser::class . ' #3: the password hash is not bcrypt or argon2.',
            $first->getDisplay(),
        );
        self::assertStringContainsString(
            'Done: 2 exported, 1 refused (unsupported hash), 0 failed.',
            $first->getDisplay(),
        );
        self::assertSame('00000000-0000-4000-8000-000000000001', $bcrypt->keycloakId);
        self::assertSame('00000000-0000-4000-8000-000000000002', $argon->keycloakId);
        self::assertStringContainsString('Done: 0 exported, 1 refused', $second->getDisplay());
        self::assertCount(2, $app->keycloak->requestsTo('POST', self::USERS));
    }

    public function testADryRunCallsNothingAndAFailureIsReported(): void
    {
        $source = new InMemoryUserSource([new AppUser('1', password_hash('one', PASSWORD_BCRYPT))]);
        $app = self::exportApp($source);

        $dry = self::command($app, Console\ExportUsersCommand::class, ['--dry-run' => true]);
        self::assertStringContainsString('WOULD EXPORT ' . AppUser::class . ' #1', $dry->getDisplay());
        self::assertStringContainsString(
            'Dry run: 1 exported, 0 refused (unsupported hash), 0 failed.',
            $dry->getDisplay(),
        );
        self::assertSame([], $app->keycloak->requestsTo('POST', self::USERS));

        $app->keycloak->failWith('POST', self::USERS, 500, '{"error":"unknown_error"}');
        $failed = self::command($app, Console\ExportUsersCommand::class, ['--class' => [AppUser::class]]);
        self::assertSame(1, $failed->getStatusCode());
        self::assertStringContainsString('FAILED ' . AppUser::class . ' #1: ', $failed->getDisplay());
        self::assertNull($source->users[0]->keycloakId);
    }

    public function testExitsWithZeroWhenEveryUserIsExportedAndWithOneOnARefusalAndAFailure(): void
    {
        $ok = self::exportApp(new InMemoryUserSource([new AppUser('1', password_hash('one', PASSWORD_BCRYPT))]));
        self::assertSame(0, self::command($ok, Console\ExportUsersCommand::class)->getStatusCode());

        $mixed = self::exportApp(new InMemoryUserSource([
            new AppUser('1', password_hash('one', PASSWORD_BCRYPT)),
            new AppUser('2', md5('two')),
        ]));
        $mixed->keycloak->failWith('POST', self::USERS, 500, '{"error":"unknown_error"}');
        $tester = self::command($mixed, Console\ExportUsersCommand::class);
        self::assertStringContainsString(
            'Done: 0 exported, 1 refused (unsupported hash), 1 failed.',
            $tester->getDisplay(),
        );
        self::assertSame(1, $tester->getStatusCode());
    }

    public function testExportNeedsAUserSourceAndAConfiguredClass(): void
    {
        $noSource = self::command(new App(), Console\ExportUsersCommand::class);
        $unknown = self::command(
            self::exportApp(new InMemoryUserSource()),
            Console\ExportUsersCommand::class,
            ['--class' => ['App\Other']],
        );
        $none = self::command(
            new App(
                definitions: [ExportableUserSourceInterface::class => new InMemoryUserSource()],
                replace: ['user_entities' => []],
            ),
            Console\ExportUsersCommand::class,
        );

        self::assertSame(1, $noSource->getStatusCode());
        self::assertStringContainsString(
            'No user source: bind ' . ExportableUserSourceInterface::class,
            $noSource->getDisplay(),
        );
        self::assertSame(1, $unknown->getStatusCode());
        self::assertStringContainsString('ERROR  Not configured in user_entities: App\Other.', $unknown->getDisplay());
        self::assertStringNotContainsString('Done', $unknown->getDisplay());
        self::assertStringContainsString(
            'Not configured in user_entities: any class. Configured: none.',
            $none->getDisplay(),
        );
    }

    public function testCatchesUpFromTheEventStore(): void
    {
        $app = self::catchUpApp();
        $app->keycloak->on('GET', '/admin/realms/users/events', static fn(): ResponseInterface => FakeKeycloak::json([
            ['id' => 'stored-1', 'time' => 1_766_000_000_000, 'type' => 'VERIFY_EMAIL', 'userId' => 'u-9'],
        ]));
        $app->keycloak->onJson('GET', '/admin/realms/users/admin-events', []);
        $container = $app->container();

        $first = self::runOn($container, Console\EventsCatchUpCommand::class, ['--from-start' => true]);
        $next = self::runOn($container, Console\EventsCatchUpCommand::class);

        self::assertSame(0, $first->getStatusCode());
        self::assertStringContainsString(
            'Realm users: 1 dispatched, 0 duplicates, cursor at 2025-12-17',
            $first->getDisplay(),
        );
        self::assertStringContainsString('Realm users: 0 dispatched', $next->getDisplay());
        // The stored cursor wins over --from-start: nothing is read again.
        self::assertStringContainsString(
            'Realm users: 0 dispatched, 0 duplicates',
            self::runOn($container, Console\EventsCatchUpCommand::class, ['--from-start' => true])->getDisplay(),
        );
        self::assertCount(1, $app->dispatcher->getEvents());
        // The app reads the same cursor from the container, as with the Laravel bridge.
        $cursor = $container->get(CatchUpCursorStoreInterface::class);
        self::assertInstanceOf(CatchUpCursorStoreInterface::class, $cursor);
        self::assertNotNull($cursor->load('users'));
    }

    public function testTheCatchUpKeepsTheAppsOwnCursorStore(): void
    {
        $cursors = new class implements CatchUpCursorStoreInterface {
            /** @var array<string, EventFeedCursor> */
            public array $saved = [];

            public function load(string $realm): ?EventFeedCursor
            {
                return $this->saved[$realm] ?? null;
            }

            public function save(string $realm, EventFeedCursor $cursor): void
            {
                $this->saved[$realm] = $cursor;
            }
        };
        $app = new App(
            ['events' => ['catch_up' => ['enabled' => true, 'client_id' => 'reader', 'client_secret' => 's']]],
            [CatchUpCursorStoreInterface::class => $cursors],
        );
        $app->keycloak->onJson('GET', '/admin/realms/users/events', []);
        $app->keycloak->onJson('GET', '/admin/realms/users/admin-events', []);

        self::command($app, Console\EventsCatchUpCommand::class, ['--since' => '2026-01-01']);

        self::assertArrayHasKey('users', $cursors->saved);
    }

    public function testTheCatchUpChecksItsOptionsAndItsConfiguration(): void
    {
        $off = self::command(new App(), Console\EventsCatchUpCommand::class);
        self::assertSame(1, $off->getStatusCode());
        self::assertStringContainsString(
            'apacheborys/yii3-keycloak-bridge.events.catch_up.enabled is false',
            $off->getDisplay(),
        );

        $app = self::catchUpApp();
        $noCursor = self::command($app, Console\EventsCatchUpCommand::class);
        self::assertSame(1, $noCursor->getStatusCode());
        self::assertStringContainsString(
            'ERROR  No cursor is stored for realm users. Run once with --since=now (or a date) or --from-start. If a '
            . 'cursor was stored before, its store was emptied: run keycloak:events:reconcile too.',
            $noCursor->getDisplay(),
        );
        self::assertStringContainsString(
            '--since: "not a date" is not a date.',
            self::command($app, Console\EventsCatchUpCommand::class, ['--since' => 'not a date'])->getDisplay(),
        );
        $invalidOptions = [
            ['--max-pages' => '1x'],
            ['--max-pages' => 'x1'],
            ['--max-pages' => "1\n"],
            ['--realm' => ''],
        ];
        foreach ($invalidOptions as $options) {
            $invalid = self::command($app, Console\EventsCatchUpCommand::class, $options);
            self::assertSame(2, $invalid->getStatusCode());
            self::assertStringContainsString(
                'ERROR  --realm must be a name and --max-pages a whole number.',
                $invalid->getDisplay(),
            );
        }

        $app->keycloak->onJson('GET', '/admin/realms/other/events', []);
        $app->keycloak->onJson('GET', '/admin/realms/other/admin-events', []);
        self::assertStringContainsString(
            'Realm other: 0 dispatched, 0 duplicates',
            self::command(
                $app,
                Console\EventsCatchUpCommand::class,
                ['--realm' => 'other', '--since' => 'now'],
            )->getDisplay(),
        );
    }

    public function testReconcilesWithTheAppsLocalUsers(): void
    {
        $present = '00000000-0000-4000-8000-000000000001';
        $gone = '00000000-0000-4000-8000-000000000002';
        $iterator = new readonly class ([$present, $gone]) implements LocalUserIteratorInterface {
            /**
             * @param list<string> $ids
             */
            public function __construct(private array $ids) {}

            public function keycloakUserIds(string $realm): iterable
            {
                return $this->ids;
            }
        };
        $app = new App(definitions: [LocalUserIteratorInterface::class => $iterator]);
        $user = ['id' => $present, 'username' => 'present@example.test', 'createdTimestamp' => 1_766_000_000_000];
        $app->keycloak->on(
            'GET',
            self::USERS,
            static fn(RequestInterface $request): ResponseInterface => FakeKeycloak::json(
                str_contains($request->getUri()->getQuery(), 'first=0') ? [$user] : [],
            ),
        );

        $tester = self::command($app, Console\EventsReconcileCommand::class);

        self::assertSame(0, $tester->getStatusCode());
        self::assertStringContainsString(
            'Realm users: 1 users reconciled, 1 local users missing in Keycloak.',
            $tester->getDisplay(),
        );
    }

    public function testReconcileWithoutLocalUsersAndItsOptions(): void
    {
        $app = new App();
        $app->keycloak->onJson('GET', '/admin/realms/other/users', []);

        self::assertStringContainsString(
            'Realm other: 0 users reconciled, 0 local users missing in Keycloak (no LocalUserIteratorInterface bound).',
            self::command(
                $app,
                Console\EventsReconcileCommand::class,
                ['--realm' => 'other', '--since' => '2026-01-01'],
            )->getDisplay(),
        );
        self::assertStringContainsString(
            '--since: "yesterday-ish" is not a date.',
            self::command($app, Console\EventsReconcileCommand::class, ['--since' => 'yesterday-ish'])->getDisplay(),
        );
        $noRealm = self::command($app, Console\EventsReconcileCommand::class, ['--realm' => '']);
        self::assertSame(2, $noRealm->getStatusCode());
        self::assertStringContainsString('ERROR  --realm must be a name.', $noRealm->getDisplay());
    }

    /**
     * @param class-string<KeycloakCommand> $class
     * @param array<string, mixed> $input
     */
    private static function command(App $app, string $class, array $input = []): CommandTester
    {
        return self::runOn($app->container(), $class, $input);
    }

    /**
     * @param class-string<KeycloakCommand> $class
     * @param array<string, mixed> $input
     */
    private static function runOn(ContainerInterface $container, string $class, array $input = []): CommandTester
    {
        $tester = new CommandTester(new $class($container));
        $tester->execute($input);

        return $tester;
    }

    private static function catchUpApp(): App
    {
        return new App(
            ['events' => ['catch_up' => ['enabled' => true, 'client_id' => 'reader', 'client_secret' => 's']]],
        );
    }

    private static function exportApp(InMemoryUserSource $source): App
    {
        $app = new App(definitions: [ExportableUserSourceInterface::class => $source]);
        /** @var ArrayObject<string, string> $created */
        $created = new ArrayObject();
        $app->keycloak->on('POST', self::USERS, static function (
            RequestInterface $request,
        ) use ($created): ResponseInterface {
            /** @var array{email: string} $body */
            $body = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);
            $created[$body['email']] = sprintf('00000000-0000-4000-8000-%012d', count($created) + 1);

            return new Response(201);
        });
        $app->keycloak->onJson('GET', '/admin/realms/users/roles', []);
        $app->keycloak->on('GET', self::USERS, static function (
            RequestInterface $request,
        ) use ($created): ResponseInterface {
            parse_str($request->getUri()->getQuery(), $query);
            $email = is_string($query['email'] ?? null) ? $query['email'] : '';
            $id = $created[$email] ?? null;

            return FakeKeycloak::json(is_string($id) ? [self::keycloakUser($id, $email)] : []);
        });
        $app->keycloak->otherwise(static function (RequestInterface $request) use ($created): ?ResponseInterface {
            $id = substr($request->getUri()->getPath(), strlen(self::USERS) + 1);
            $email = array_search($id, $created->getArrayCopy(), true);

            return $request->getMethod() === 'GET' && is_string($email)
                ? FakeKeycloak::json(self::keycloakUser($id, $email))
                : null;
        });

        return $app;
    }

    /**
     * @return array<string, mixed>
     */
    private static function keycloakUser(string $id, string $email): array
    {
        return [
            'id' => $id,
            'username' => $email,
            'email' => $email,
            'createdTimestamp' => 1_766_000_000_000,
            'enabled' => true,
        ];
    }

    /**
     * @param ArrayObject<int, string> $realms
     */
    private static function withAttributeService(ArrayObject $realms, ?RuntimeException $failure = null): App
    {
        $attributes = new readonly class ($realms, $failure) implements
            KeycloakUserIdentifierAttributeServiceInterface {
            /**
             * @param ArrayObject<int, string> $realms
             */
            public function __construct(private ArrayObject $realms, private ?RuntimeException $failure) {}

            public function ensureUserIdentifierAttribute(string $realm, EnsureUserIdentifierAttributeDto $dto): void
            {
                if ($this->failure !== null) {
                    throw $this->failure;
                }

                $this->realms[] = $realm;
            }
        };

        return new App(definitions: [
            KeycloakBootstrapper::class => static fn(BridgeServices $services): KeycloakBootstrapper
                => new KeycloakBootstrapper($attributes, $services->userEntities()),
        ]);
    }
}
