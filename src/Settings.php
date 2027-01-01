<?php

declare(strict_types=1);

namespace Apacheborys\Yii3KeycloakBridge;

use Apacheborys\KeycloakBridgeCore\Config\BridgeConfig;
use Apacheborys\KeycloakBridgeCore\Config\ConfigReader;
use Apacheborys\Yii3KeycloakBridge\Migration\MigrationSettings;
use InvalidArgumentException;
use Psr\SimpleCache\CacheInterface;

/**
 * The bridge's params (keycloak-cluster TDD-006 §4.4.1): the keys every bridge has, checked by the core's
 * BridgeConfig, and the two keys of this bridge, read with the same reader so that the errors look alike.
 */
final readonly class Settings
{
    /** The params key the app sets the bridge's configuration under. */
    public const string PARAMS = 'apacheborys/yii3-keycloak-bridge';

    /** The identity is built from the token, with no read of a user store. */
    public const string USER_TOKEN = 'token';

    /** The identity is the app's IdentityRepositoryInterface::findIdentity() of the token's local id. */
    public const string USER_REPOSITORY = 'repository';

    /**
     * @param string $cache the container id of the PSR-16 cache (or PSR-6 pool) the bridge caches in
     */
    public function __construct(
        public BridgeConfig $config,
        public string $userMode,
        public string $cache,
        public MigrationSettings $migration = new MigrationSettings(),
    ) {}

    /**
     * @param array<mixed> $params the app's params under PARAMS
     *
     * @throws InvalidArgumentException naming the first wrong key
     */
    public static function fromParams(array $params): self
    {
        $reader = new ConfigReader($params, self::PARAMS);

        return new self(
            BridgeConfig::fromArray($params, self::PARAMS),
            $reader->oneOf('security.user', [self::USER_TOKEN, self::USER_REPOSITORY], self::USER_TOKEN),
            $reader->string('cache', CacheInterface::class),
            MigrationSettings::fromParams($params, self::PARAMS),
        );
    }
}
