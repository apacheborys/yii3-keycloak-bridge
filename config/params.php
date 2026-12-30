<?php

declare(strict_types=1);

use Apacheborys\Yii3KeycloakBridge\Console;
use Apacheborys\Yii3KeycloakBridge\Settings;
use Psr\SimpleCache\CacheInterface;

/*
 * The bridge's defaults (keycloak-cluster TDD-006 §4.4.1). The app sets its values in config/common/params.php
 * under the same key; yiisoft/config merges them over these. Lists are empty here, so an app's list is not
 * merged with a default one. The keys and defaults are the Laravel bridge's; BridgeConfig checks them.
 */
return [
    Settings::PARAMS => [
        'base_url' => '',
        'client_realm' => '',
        'client_id' => '',
        'client_secret' => '',
        'callsign' => '',
        // Container id of the PSR-16 cache (or PSR-6 pool): signing keys, realm list, event ids, catch-up cursor.
        'cache' => CacheInterface::class,
        'http' => ['timeout' => 10.0, 'connect_timeout' => 5.0],
        'realm_list_ttl' => 3600,
        'signing_keys' => [
            'ttl' => 600,
            'refresh_interval' => 30,
            'stale_grace' => 3600,
            'discovery_ttl' => 3600,
            'refresh_ahead_ratio' => 0.2,
            'cold_start_wait_ms' => 1000,
        ],
        'security' => [
            'allowed_issuers' => [],
            'allowed_audiences' => [],
            'expose_infrastructure_failure_status' => true,
            'user' => Settings::USER_TOKEN,
        ],
        'user_entities' => [],
        'events' => [
            'enabled' => false,
            'path' => '/keycloak/events',
            'secrets' => [],
            'tolerance' => 300,
            'dedupe_ttl' => 345_600,
            'catch_up' => [
                'enabled' => false,
                'realm' => null,
                'client_id' => null,
                'client_secret' => null,
                'overlap_ms' => 60_000,
            ],
            'reconcile' => ['realm' => null],
            'lock_ttl' => 900,
        ],
    ],

    'yiisoft/yii-console' => [
        'commands' => [
            'keycloak:bootstrap' => Console\BootstrapCommand::class,
            'keycloak:check' => Console\CheckCommand::class,
            'keycloak:signing-keys:refresh' => Console\RefreshSigningKeysCommand::class,
            'keycloak:users:export' => Console\ExportUsersCommand::class,
            'keycloak:events:catch-up' => Console\EventsCatchUpCommand::class,
            'keycloak:events:reconcile' => Console\EventsReconcileCommand::class,
            'keycloak:events:status' => Console\EventsStatusCommand::class,
        ],
    ],
];
