<?php

declare(strict_types=1);

namespace Apacheborys\Yii3KeycloakBridge\Migration;

use Apacheborys\KeycloakBridgeCore\Migration\PasswordForward;
use Apacheborys\KeycloakBridgeCore\Migration\PasswordForwardStoreInterface;
use Apacheborys\KeycloakBridgeCore\Migration\PasswordSealer;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Override;
use PDO;
use PDOException;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use RuntimeException;
use Throwable;

/**
 * The password forwards in a table of the app's database (keycloak-cluster TDD-010 §4.4), over PDO, so it works with
 * yiisoft/db, Cycle or plain PDO: one row per Keycloak id, a newer forward replaces the older one. The password is
 * sealed with the configured secret. On the app's PDO, inside its transaction, the row is an outbox;
 * `keycloak:passwords:forward` sends it. The app creates the table with schema(), in its own migration.
 */
final readonly class PdoPasswordForwardStore implements PasswordForwardStoreInterface
{
    /** UTC, fixed width: it sorts as text on every database. */
    private const string DATE_FORMAT = 'Y-m-d H:i:s.u';

    public function __construct(
        private PDO $pdo,
        private PasswordSealer $sealer,
        private string $table = MigrationSettings::DEFAULT_TABLE,
        private LoggerInterface $logger = new NullLogger(),
    ) {
        self::checkTable($table);
    }

    /**
     * The statements that create the table, for SQLite, MySQL and PostgreSQL alike.
     *
     * @return list<string>
     */
    public static function schema(string $table = MigrationSettings::DEFAULT_TABLE): array
    {
        self::checkTable($table);

        return [
            sprintf(
                'CREATE TABLE %s (id VARCHAR(36) NOT NULL PRIMARY KEY, realm VARCHAR(255) NOT NULL, '
                . 'keycloak_id VARCHAR(36) NOT NULL, password TEXT NOT NULL, created_at CHAR(26) NOT NULL, '
                . 'attempts INTEGER NOT NULL DEFAULT 0)',
                $table,
            ),
            sprintf('CREATE UNIQUE INDEX %1$s_keycloak_id ON %1$s (keycloak_id)', $table),
            sprintf('CREATE INDEX %1$s_created_at ON %1$s (created_at)', $table),
        ];
    }

    #[Override]
    public function add(PasswordForward $forward): void
    {
        $row = [
            $forward->id,
            $forward->realm,
            $forward->keycloakId,
            $this->sealer->seal($forward->plainPassword),
            $forward->createdAt->setTimezone(new DateTimeZone('UTC'))->format(self::DATE_FORMAT),
            $forward->attempts,
        ];

        try {
            $this->replace($row);
        } catch (PDOException $e) {
            if (!self::isUniqueViolation($e)) {
                throw $e;
            }

            // Another request wrote a forward of the same user between the delete and the insert: this one is newer.
            $this->replace($row);
        }
    }

    #[Override]
    public function due(int $limit): iterable
    {
        $statement = $this->pdo->prepare(sprintf(
            'SELECT id, realm, keycloak_id, password, created_at, attempts FROM %s ORDER BY created_at, id LIMIT %d',
            $this->table,
            $limit,
        ));
        $statement->execute();

        /** @var list<array{id: string, realm: string, keycloak_id: string, password: string, created_at: string, attempts: int|string}> $rows */
        $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
        $forwards = [];
        foreach ($rows as $row) {
            $id = $row['id'];
            try {
                $plain = $this->sealer->open($row['password']);
            } catch (RuntimeException) {
                $this->logger->warning(
                    'Keycloak password forward {id} cannot be opened (the secret changed?): it is deleted unsent.',
                    ['id' => $id],
                );
                $this->remove($id);

                continue;
            }

            $forwards[] = new PasswordForward(
                $id,
                $row['realm'],
                $row['keycloak_id'],
                $plain,
                new DateTimeImmutable($row['created_at'], new DateTimeZone('UTC')),
                (int) $row['attempts'],
            );
        }

        return $forwards;
    }

    #[Override]
    public function remove(string $id): void
    {
        $this->pdo->prepare(sprintf('DELETE FROM %s WHERE id = ?', $this->table))->execute([$id]);
    }

    #[Override]
    public function attemptFailed(string $id, int $attempts): void
    {
        $this->pdo->prepare(sprintf('UPDATE %s SET attempts = ? WHERE id = ?', $this->table))
            ->execute([$attempts, $id]);
    }

    /**
     * Deletes the user's forward and inserts the new one, in a transaction, or in a savepoint of the app's.
     *
     * @param list<int|string> $row
     */
    private function replace(array $row): void
    {
        $own = !$this->pdo->inTransaction();
        $own ? $this->pdo->beginTransaction() : $this->pdo->exec('SAVEPOINT keycloak_forward');
        try {
            $this->pdo->prepare(sprintf('DELETE FROM %s WHERE keycloak_id = ?', $this->table))->execute([$row[2]]);
            $this->pdo->prepare(sprintf(
                'INSERT INTO %s (id, realm, keycloak_id, password, created_at, attempts) VALUES (?, ?, ?, ?, ?, ?)',
                $this->table,
            ))->execute($row);
        } catch (Throwable $e) {
            $own ? $this->pdo->rollBack() : $this->pdo->exec('ROLLBACK TO SAVEPOINT keycloak_forward');

            throw $e;
        }

        $own ? $this->pdo->commit() : $this->pdo->exec('RELEASE SAVEPOINT keycloak_forward');
    }

    private static function checkTable(string $table): void
    {
        if (preg_match('/^[A-Za-z_]\w*\z/', $table) !== 1) {
            throw new InvalidArgumentException(sprintf(
                'The forward table name "%s" is not a plain identifier.',
                $table,
            ));
        }
    }

    /**
     * SQLSTATE 23000 (SQLite, MySQL) or 23505 (PostgreSQL).
     */
    private static function isUniqueViolation(PDOException $e): bool
    {
        return in_array($e->errorInfo[0] ?? '', ['23000', '23505'], true);
    }
}
