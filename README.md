# Yii3 Keycloak bridge

Keycloak for Yii3 apps, built on [keycloak-bridge-core](https://github.com/apacheborys/keycloak-bridge-core) and
[keycloak-psr15-middleware](https://github.com/apacheborys/keycloak-psr15-middleware):

- authentication of API requests with Keycloak access tokens;
- local users mapped to Keycloak, and the user-profile bootstrap;
- the migration of the existing users to Keycloak with their password hashes, and the forward of the passwords your
  app changes until the login moves to Keycloak;
- Keycloak events: the signed webhook, the catch-up and the reconcile.

The answers, the commands and the configuration keys are those of the Symfony bundle and the Laravel bridge. The
design is
[TDD-006](https://github.com/apacheborys/keycloak-cluster/blob/main/docs/architecture/tdd/TDD-006-psr15-middleware-psr16-and-yii3.md)
§4.4 in the demo stand, [keycloak-cluster](https://github.com/apacheborys/keycloak-cluster).

## Status

Released as GitHub tags (latest: 0.2.0). The package is not on Packagist. Install it from GitHub:

```json
{
    "repositories": [
        { "type": "vcs", "url": "https://github.com/apacheborys/yii3-keycloak-bridge" },
        { "type": "vcs", "url": "https://github.com/apacheborys/keycloak-psr15-middleware" },
        { "type": "vcs", "url": "https://github.com/apacheborys/keycloak-bridge-core" },
        { "type": "vcs", "url": "https://github.com/apacheborys/keycloak-php-client" }
    ],
    "require": { "apacheborys/yii3-keycloak-bridge": "^0.2" }
}
```

Requirements:
- PHP 8.4 or 8.5 (yiisoft/router 4.1 does not support 8.6 yet);
- `yiisoft/config` and `yiisoft/di`;
- `yiisoft/auth` 3.3.1 or later;
- `yiisoft/router` 4.1 or later, with an implementation;
- a PSR-16 cache and a PSR-14 dispatcher in the container;
- for the scheduled jobs, a `yiisoft/mutex` driver.

The `yiisoft/app-api` template has all of them except the cache and `yiisoft/auth`.

## Configuration

`yiisoft/config` merges the package's params, DI definitions and route into the app. Set the values in
`config/common/params.php`:

```php
'apacheborys/yii3-keycloak-bridge' => [
    'base_url' => $_ENV['KEYCLOAK_BASE_URL'],
    'client_realm' => 'users',
    'client_id' => $_ENV['KEYCLOAK_CLIENT_ID'],
    'client_secret' => $_ENV['KEYCLOAK_CLIENT_SECRET'],
    'callsign' => 'my-app',                          // prefixes local ids and roles in Keycloak
    'security' => [
        'allowed_issuers' => ['https://sso.example.com/realms/users'],
        'allowed_audiences' => ['my-api'],
        'user' => 'token',                           // or 'repository'
    ],
    'user_entities' => [
        App\User\User::class => [
            'realm' => 'users',
            'attributes_map' => [['property' => 'id']],
        ],
    ],
    'events' => ['enabled' => true, 'secrets' => [$_ENV['KEYCLOAK_EVENTS_SECRET']]],
],
```

The other keys and their defaults are in [config/params.php](config/params.php): the HTTP timeouts, the signing-key
cache, the events path, the catch-up and the reconcile. An error names its key, for example
`apacheborys/yii3-keycloak-bridge.base_url must be a non-blank string.`. You see it when a service is first used,
or when `./yii keycloak:check` runs.

The container must give:

| Entry | Used for |
|---|---|
| `Psr\SimpleCache\CacheInterface`, or the id in `cache` | signing keys, the realm list, event ids, the catch-up cursor. Use a shared cache (Redis, Memcached, files): `keycloak:check` warns on `ArrayCache` and `NullCache` |
| `Psr\EventDispatcher\EventDispatcherInterface` | the Keycloak events (`yiisoft/event-dispatcher`) |
| `Psr\Http\Client\ClientInterface` (optional) | calls to Keycloak. Without it: Guzzle with `http.timeout` and `http.connect_timeout` |
| `Psr\Log\LoggerInterface` (optional) | refusals and failures; never tokens or secrets |

## Authentication

Add the middleware to API routes:

```php
use Apacheborys\KeycloakPsr15\KeycloakAuthenticationMiddleware;
use Yiisoft\Router\Route\Get;

new Get('/me', action: MeAction::class, middlewares: [KeycloakAuthenticationMiddleware::class]),
```

- An accepted request carries the identity under `Yiisoft\Auth\Middleware\Authentication::class`, where
  `yiisoft/auth` puts it, and the `AcceptedToken` under `AcceptedToken::class`.
- `security.user: token` (default): the identity is a `KeycloakIdentity`. `getId()` is the local id from the token.
  It also has `getSubject()`, `getRoles()`, `hasRole()` and `getToken()`. No user store is read.
- `security.user: repository`: the identity is what your `Yiisoft\Auth\IdentityRepositoryInterface::findIdentity()`
  returns for the local id. No user means `401 local_user_not_found`.
- A refusal answers `{"message": "Authentication failed.", "reason": "<code>"}` with the other apps' statuses:
  401, or 403, 429, 502 and 503 for a Keycloak failure. With `expose_infrastructure_failure_status: false`, every
  refusal is 401. A request without a token gets `{"message": "Authentication required."}` (401), as in the
  other apps.

`KeycloakAuthenticationMethod` is the same check as a `yiisoft/auth` authenticator, for `Composite` with other
methods. A refusal is then `yiisoft/auth`'s own 401, without the reason or the 503 of an outage, so use the
middleware for API routes.

**While Keycloak is down** the check fails closed. A token signed with a key that is already in the cache is still
accepted. A token whose key is not cached gets 401 `token_validation_failed` once the HTTP client gives up: connect
5 seconds and 10 in all by default (`http.connect_timeout`, `http.timeout`). The stand measured it
(keycloak-cluster TDD-006 §5).

## Commands

| Command | Does |
|---|---|
| `keycloak:check` | builds the configuration, reads the mapped properties of one pending user per class, checks the client credentials, warns on an in-memory cache |
| `keycloak:bootstrap [--class=…]` | creates or reconciles the user-profile attributes and JWT mappers |
| `keycloak:signing-keys:refresh [--realm=…]` | fetches the signing keys into the cache, for a scheduler |
| `keycloak:migration:preflight [--class=…] [--batch=100]` | checks what a migration needs, writing nothing |
| `keycloak:users:migrate [--class=…] [--batch=100] [--limit=] [--dry-run] [--after=] [--verify] [--report=] [--refuse-without-hash]` | moves the users to Keycloak; exit 1 on a conflict or a failure |
| `keycloak:passwords:forward [--limit=100]` | sends the passwords the app changed; every minute |
| `keycloak:users:legacy-report [--class=…] [--batch=100] [--list]` | counts migrated users still on a legacy hash |
| `keycloak:users:export [--class=…] [--dry-run]` | deprecated, goes in 0.4: creates the pending users in Keycloak with their password hashes |
| `keycloak:events:catch-up [--realm=] [--since=] [--from-start] [--max-pages=]` | dispatches the events stored since the last run (needs `events.catch_up.enabled`) |
| `keycloak:events:reconcile [--realm=] [--since=]` | dispatches an event for every Keycloak user and for every local user missing there |
| `keycloak:events:status [--job=catch-up] [--realm=] [--max-age=30m]` | says when the job last succeeded; exit 1 if too long ago, for monitoring |

### Moving users to Keycloak

Since 0.3, `keycloak:users:migrate` links the users Keycloak already has under their local id, creates the others,
marks each only if its password did not change meanwhile, retries, resumes and reports. It reads your users through
the core's `MigrationUserSourceInterface`, which you bind. Until the login moves to Keycloak, your app forwards the
passwords it changes, and a Keycloak password change empties the local hash. The steps are in
[docs/migrating-users.md](docs/migrating-users.md).

### The users to export (deprecated)

Yii3 has no standard user store, so the export reads your users through one interface that you bind in DI. A
sketch on `yiisoft/db`, which also gives the reconcile its local users:

```php
use Apacheborys\KeycloakBridgeCore\Events\LocalUserIteratorInterface;
use Apacheborys\KeycloakPhpClient\Entity\KeycloakUserInterface;
use Apacheborys\Yii3KeycloakBridge\Export\ExportableUserSourceInterface;

final readonly class UserSource implements ExportableUserSourceInterface, LocalUserIteratorInterface
{
    public function __construct(private ConnectionInterface $db) {}

    public function pending(string $className): iterable
    {
        foreach ((new Query($this->db))->from('users')->where(['keycloak_id' => null])->each() as $row) {
            yield User::fromRow($row);
        }
    }

    public function passwordHash(KeycloakUserInterface $user): ?string
    {
        return $user instanceof User ? $user->passwordHash : null;
    }

    public function markExported(KeycloakUserInterface $user, string $keycloakId): void
    {
        $this->db->createCommand()
            ->update('users', ['keycloak_id' => $keycloakId], ['id' => $user->getId()])
            ->execute();
    }

    public function keycloakUserIds(string $realm): iterable
    {
        return (new Query($this->db))->select('keycloak_id')->from('users')
            ->where(['not', ['keycloak_id' => null]])->column();
    }
}
```

bcrypt, argon2i and argon2id hashes are sent as they are, and the user's first login in Keycloak checks the
original password. Any other hash is refused for that user and reported. `markExported()` is called after each
user, so a rerun continues where the last one stopped. The command exits with 1 on any refusal or failure.

If `markExported()` itself fails after Keycloak created the user, the command reports `FAILED` and the rerun
reports Keycloak's conflict for that user: store its Keycloak id by hand. The Laravel bridge has the same limit.

## Events

With `events.enabled`, the bridge adds `POST /keycloak/events` (or `events.path`) for the
[event delivery extension](https://github.com/apacheborys/keycloak-event-delivery). The signature authenticates
it. Listen for the events in `config/common/events.php`:

```php
use Apacheborys\KeycloakPhpClient\Event\KeycloakEvent;

return [
    KeycloakEvent::class => [[UserSync::class, 'onKeycloakEvent']],
];
```

Listeners must be idempotent: an event can come twice, by the webhook and by the catch-up.

The catch-up keeps its cursor in the bridge's cache. `CatchUpCursorStoreInterface` is a DI entry, so an app reads
the cursor from it, or binds its own store to keep the cursor elsewhere.

### On a schedule

Since 0.2, run the catch-up in the background, and the reconcile more rarely, as a safety net for events that
expired or committed late. Yii3 has no scheduler, so use cron:

```cron
*/10 * * * * cd /app && ./yii keycloak:events:catch-up
17 3 * * *   cd /app && ./yii keycloak:events:reconcile
*/5 * * * *  cd /app && ./yii keycloak:events:status --max-age=30m || alert-somebody
```

- Run `./yii keycloak:events:catch-up --since=now` once when you deploy it, so the first scheduled run has a cursor.
- Bind a `Yiisoft\Mutex\MutexFactoryInterface` (for example `yiisoft/mutex-file` on one host, `yiisoft/mutex-redis`
  on several). The commands then take a lock per realm, so runs never overlap, a manual one included. A run that
  finds the lock held prints `another run holds the lock; skipped` and exits 0. A file mutex goes with its
  process; a Redis mutex expires after its factory's TTL (`events.lock_ttl` reaches only a `JobLockInterface` of
  your own). Without a mutex the commands warn, and so does `keycloak:check`. To use another lock, bind
  `Apacheborys\KeycloakBridgeCore\Events\JobLockInterface`.
- `keycloak:events:status` exits 1 when no run succeeded within `--max-age`, or never. It reads only the cache, so
  it answers while Keycloak is down. The last runs are kept in the cache (`JobStatusStoreInterface`, a DI entry).

## Development

Run the checks with `composer check`. In keycloak-cluster, `make test REPO=yii3-keycloak-bridge` runs the CI
workflow locally on PHP 8.4 and 8.5: PHP-CS-Fixer, PHP_CodeSniffer, PHPStan max, Rector, the dependency analyser,
PHPUnit with a line-coverage floor, and Infection. The tests build the container with `yiisoft/di` from the
package's own config files, and call a fake Keycloak that signs real tokens.

## License

MIT, see [LICENSE](LICENSE).
