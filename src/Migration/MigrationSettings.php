<?php

declare(strict_types=1);

namespace Apacheborys\Yii3KeycloakBridge\Migration;

use Apacheborys\KeycloakBridgeCore\Assembly\BridgeServices;
use Apacheborys\KeycloakBridgeCore\Config\ConfigReader;
use InvalidArgumentException;
use PDO;

/**
 * The `migration` params (keycloak-cluster TDD-010): moving the app's users into Keycloak and forwarding the passwords
 * the app changes.
 */
final readonly class MigrationSettings
{
    public const string DEFAULT_TABLE = 'keycloak_password_forwards';

    /**
     * @param int $lockTtl seconds a migration run holds its lock at most
     * @param string $pdo the container id of the PDO connection of the forward table
     * @param string $secret seals each waiting password; at least 16 bytes when the forward is used
     */
    public function __construct(
        public int $lockTtl = BridgeServices::MIGRATION_LOCK_TTL,
        public string $pdo = PDO::class,
        public string $table = self::DEFAULT_TABLE,
        #[\SensitiveParameter]
        public string $secret = '',
    ) {
        if ($lockTtl < 60) {
            throw new InvalidArgumentException('migration.lock_ttl must be at least 60 seconds.');
        }
    }

    /**
     * @param array<mixed> $params the app's params under Settings::PARAMS
     */
    public static function fromParams(array $params, string $prefix): self
    {
        $reader = new ConfigReader($params, $prefix);

        return new self(
            $reader->int('migration.lock_ttl', BridgeServices::MIGRATION_LOCK_TTL),
            $reader->string('migration.forward.pdo', PDO::class),
            $reader->string('migration.forward.table', self::DEFAULT_TABLE),
            $reader->optionalString('migration.forward.secret') ?? '',
        );
    }
}
