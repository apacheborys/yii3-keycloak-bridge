# Moving users into Keycloak

The bridge moves your users into Keycloak with their passwords. Until the login moves to Keycloak, it also forwards
the passwords your app changes. The design is in keycloak-cluster
[TDD-010](https://github.com/apacheborys/keycloak-cluster/blob/main/docs/architecture/tdd/TDD-010-bulk-migration-and-cutover.md)
and ADRs 0019 and 0020.

## Setup

Keycloak needs the
[keycloak-legacy-hash](https://github.com/apacheborys/keycloak-legacy-password-hash-provider-extension) provider on
every node. It checks the first login against the exported hash, then re-hashes the password into Keycloak's own
algorithm.

Yii3 has no standard user store, so you bind two of the core's interfaces in DI:
- `MigrationUserSourceInterface` reads your users and marks them migrated;
- `LocalPasswordHashesInterface` empties a user's local hash.

A sketch on `yiisoft/db`:

```php
use Apacheborys\KeycloakBridgeCore\Migration\LocalPasswordHashesInterface;
use Apacheborys\KeycloakBridgeCore\Migration\MigrationCandidate;
use Apacheborys\KeycloakBridgeCore\Migration\MigrationUserSourceInterface;
use Apacheborys\KeycloakPhpClient\DTO\PasswordDto;

final readonly class UserMigration implements MigrationUserSourceInterface, LocalPasswordHashesInterface
{
    public function __construct(private ConnectionInterface $db) {}

    public function pending(string $className, ?string $afterKey, int $batch): iterable
    {
        return $this->read(['keycloak_id' => null], $afterKey, $batch);
    }

    public function countPending(string $className): int
    {
        return (int) (new Query($this->db))->from('users')->where(['keycloak_id' => null])->count();
    }

    public function migrated(string $className, ?string $afterKey, int $batch): iterable
    {
        return $this->read(['not', ['keycloak_id' => null]], $afterKey, $batch);
    }

    public function markMigrated(MigrationCandidate $candidate, string $keycloakId): bool
    {
        $user = $candidate->user;
        assert($user instanceof User);

        // Only if the hash is still the one read: the app may have changed the password meanwhile.
        return $this->db->createCommand()->update(
            'users',
            ['keycloak_id' => $keycloakId],
            ['id' => $candidate->key, 'keycloak_id' => null, 'password_hash' => $user->passwordHash],
        )->execute() === 1;
    }

    public function forget(string $keycloakId): bool
    {
        return $this->db->createCommand()
            ->update('users', ['password_hash' => ''], ['keycloak_id' => $keycloakId])
            ->execute() > 0;
    }

    private function read(array $condition, ?string $afterKey, int $batch): iterable
    {
        $query = (new Query($this->db))->from('users')->where($condition)->orderBy('id')->limit($batch);
        if ($afterKey !== null) {
            $query->andWhere(['>', 'id', (int) $afterKey]);
        }

        foreach ($query->all() as $row) {
            $user = User::fromRow($row);
            try {
                yield new MigrationCandidate($user, (string) $user->getId(), PasswordDto::fromPhpHash($user->passwordHash));
            } catch (\InvalidArgumentException) {
                yield new MigrationCandidate($user, (string) $user->getId(), null, 'no bcrypt or argon2 hash');
            }
        }
    }
}
```

```php
// config/common/di.php
MigrationUserSourceInterface::class => UserMigration::class,
LocalPasswordHashesInterface::class => UserMigration::class,
```

The forward table and its secret:

```php
// config/common/params.php, under 'apacheborys/yii3-keycloak-bridge'
'migration' => [
    'lock_ttl' => 7200, // seconds a migration run holds its lock at most
    'forward' => [
        'pdo' => PDO::class, // container id of the PDO connection of the forward table
        'table' => 'keycloak_password_forwards',
        'secret' => $_ENV['KEYCLOAK_FORWARD_SECRET'], // at least 16 bytes
    ],
],
```

Create the table in one of your migrations, from the statements the store gives (SQLite, MySQL and PostgreSQL):

```php
foreach (PdoPasswordForwardStore::schema('keycloak_password_forwards') as $sql) {
    $b->execute($sql);
}
```

One run at a time needs `yiisoft/mutex` (or your own `JobLockInterface`). Without one, the commands warn.

## 1. Pre-flight

```bash
./yii keycloak:migration:preflight
```

It checks three things and writes nothing:
- Keycloak answers, and the client may read the users;
- the local id attribute is declared (run `keycloak:bootstrap` first);
- a dry run of the first 100 users has no conflict and no failure.

It cannot check the legacy-hash provider or the realm's settings, so check them by hand:
- the provider's self-test, in the admin console under Provider info;
- duplicate emails;
- brute-force detection.

## 2. The migration

```bash
./yii keycloak:users:migrate --dry-run
./yii keycloak:users:migrate --report=runtime/migration.jsonl
```

For each pending user, the command does one of three things:
- it **links** the user Keycloak already has under the local id;
- it reports a **conflict** when Keycloak has two such users, or refuses the new one (409);
- otherwise it **creates** the user. A candidate with a hash sends it as it is. One without gets
  `UPDATE_PASSWORD`: the user sets a password at the first Keycloak login. With `--refuse-without-hash`, such a user
  is refused instead.

**How it runs:**
- `markMigrated()` returning false means the password changed meanwhile: the created user is removed and the next run
  takes the user again.
- It retries 429 (after `Retry-After`), 5xx, lost connections, and `markMigrated()`.
- A re-run resumes where the last one stopped. `--after=<key>` skips conflicts already reported.
- `--verify` reads back the users that have a Keycloak id.
- The report (`.jsonl` or `.csv`) has one line per user, never a hash.
- Exit 0 only when no user is a conflict or failed.

**Options:** `--class`, `--batch` (100), `--limit`.

`--concurrency` other than 1 is refused: the Keycloak client does not send requests in parallel yet.

`keycloak:users:export` still works in 0.3, over `ExportableUserSourceInterface`, and says it is deprecated. It goes
in 0.4.

## 3. Coexistence: forward the passwords your app changes

Until the login moves to Keycloak, your app still changes passwords. Add one line after each change: the
change-password form, the reset flow, an admin's edit.

```php
use Apacheborys\KeycloakBridgeCore\Migration\PasswordForwarder;

$pdo->beginTransaction();
$users->changePassword($user, $plain);
$forwarder->forward($user, $plain);   // nothing for a user without a Keycloak id
$pdo->commit();
```

**How the forward works:**
- It writes a row in the forward table. In your transaction on the same PDO, it is an outbox.
- The row holds the password sealed with `forward.secret`, and only the latest one per user. Changing the secret
  makes the waiting rows unreadable: they are deleted with a warning, and Keycloak keeps the old passwords.
- `./yii keycloak:passwords:forward` sends the rows. Run it every minute, from cron or your scheduler.
- A row is deleted once it is sent, once Keycloak no longer has the user, once Keycloak refuses the password (its
  policy), or after the fifth failure.
- Exit 1 when a password was refused or given up: Keycloak then keeps the old one. Check this before the cut-over.

**Every password change empties the local hash.** The package's events config (for `yiisoft/yii-event`) listens to
`UserPasswordChanged`. With your `LocalPasswordHashesInterface`, it empties the hash of the user with that Keycloak
id, whoever changed it, your app included. The listener is in the `events` group. The webhook dispatches under
`events-web`, so that group must include `$events`, as the Yii3 app template does. Without `yiisoft/yii-event`, add
`Apacheborys\Yii3KeycloakBridge\Migration\DropLocalHashListener` to your own PSR-14 listeners.

Every login goes through Keycloak (keycloak-cluster ADR 0020): a token your app issues from its own password check is
not legitimate. Send your app's login through Keycloak before the migration starts.

## 4. Before removing the legacy-hash provider

```bash
./yii keycloak:users:legacy-report --list
```

It counts the migrated users by the algorithm of their Keycloak password. A legacy one (`php-bcrypt`, `php-argon2`)
means the user has not logged in to Keycloak since the migration. Exit 0 when none is left and every user was read:
then the provider can go.
