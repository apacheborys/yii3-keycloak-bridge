<?php

declare(strict_types=1);

use Apacheborys\KeycloakBridgeCore\Assembly\BridgeServices;
use Apacheborys\KeycloakBridgeCore\Bootstrap\KeycloakBootstrapper;
use Apacheborys\KeycloakBridgeCore\Callsign\CallsignValuePrefixer;
use Apacheborys\KeycloakBridgeCore\Config\BridgeConfig;
use Apacheborys\KeycloakBridgeCore\Events\CacheCatchUpCursorStore;
use Apacheborys\KeycloakBridgeCore\Events\CacheJobStatusStore;
use Apacheborys\KeycloakBridgeCore\Events\CatchUpCursorStoreInterface;
use Apacheborys\KeycloakBridgeCore\Events\EventsCatchUp;
use Apacheborys\KeycloakBridgeCore\Events\EventsReconciler;
use Apacheborys\KeycloakBridgeCore\Events\JobRunner;
use Apacheborys\KeycloakBridgeCore\Events\JobStatusStoreInterface;
use Apacheborys\KeycloakBridgeCore\Events\KeycloakEventHandler;
use Apacheborys\KeycloakBridgeCore\Events\LocalUserIteratorInterface;
use Apacheborys\KeycloakBridgeCore\Events\WebhookRequestHandler;
use Apacheborys\KeycloakBridgeCore\Jwt\JwtRequestAuthenticator;
use Apacheborys\KeycloakBridgeCore\Migration\LegacyCredentialReport;
use Apacheborys\KeycloakBridgeCore\Migration\MigrationUserSourceInterface;
use Apacheborys\KeycloakBridgeCore\Migration\PasswordForwarder;
use Apacheborys\KeycloakBridgeCore\Migration\PasswordForwardStoreInterface;
use Apacheborys\KeycloakBridgeCore\Migration\UserMigrator;
use Apacheborys\KeycloakBridgeCore\SigningKeys\SigningKeyRefresher;
use Apacheborys\KeycloakPhpClient\Http\KeycloakHttpClientInterface;
use Apacheborys\KeycloakPhpClient\Service\KeycloakJwtAcceptanceServiceInterface;
use Apacheborys\KeycloakPhpClient\Service\KeycloakRealmServiceInterface;
use Apacheborys\KeycloakPhpClient\Service\KeycloakServiceInterface;
use Apacheborys\KeycloakPhpClient\Service\KeycloakUserIdentifierAttributeServiceInterface;
use Apacheborys\KeycloakPhpClient\Service\KeycloakUserManagementServiceInterface;
use Apacheborys\KeycloakPsr15\KeycloakAuthenticationMiddleware;
use Apacheborys\KeycloakPsr15\KeycloakWebhookHandler;
use Apacheborys\Yii3KeycloakBridge\Auth\IdentityResolver;
use Apacheborys\Yii3KeycloakBridge\Auth\KeycloakAuthenticationMethod;
use Apacheborys\Yii3KeycloakBridge\Di\ServicesFactory;
use Apacheborys\Yii3KeycloakBridge\Settings;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Yiisoft\Auth\Middleware\Authentication;

/*
 * Every entry is a lazy shared service (TDD-006 §4.4): a wrong configuration fails at the first use, with the
 * core's or the client's message, and `./yii keycloak:check` finds it at deploy time.
 */

/** @var array<array-key, mixed> $params */
$bridgeParams = $params[Settings::PARAMS] ?? [];
$keycloakService = static fn(BridgeServices $s): KeycloakServiceInterface => $s->keycloakService();

return [
    Settings::class => static fn(): Settings => Settings::fromParams(is_array($bridgeParams) ? $bridgeParams : []),
    BridgeConfig::class => static fn(Settings $settings): BridgeConfig => $settings->config,
    BridgeServices::class => ServicesFactory::create(...),

    KeycloakHttpClientInterface::class => static fn(BridgeServices $s): KeycloakHttpClientInterface
        => $s->keycloakHttpClient(),
    KeycloakServiceInterface::class => $keycloakService,
    KeycloakUserManagementServiceInterface::class => $keycloakService,
    KeycloakUserIdentifierAttributeServiceInterface::class => $keycloakService,
    KeycloakJwtAcceptanceServiceInterface::class => $keycloakService,
    KeycloakRealmServiceInterface::class => $keycloakService,
    CallsignValuePrefixer::class => static fn(BridgeServices $s): CallsignValuePrefixer => $s->callsignPrefixer(),
    JwtRequestAuthenticator::class => static fn(BridgeServices $s): JwtRequestAuthenticator
        => $s->jwtRequestAuthenticator(),
    KeycloakBootstrapper::class => static fn(BridgeServices $s): KeycloakBootstrapper => $s->bootstrapper(),
    SigningKeyRefresher::class => static fn(BridgeServices $s): SigningKeyRefresher => $s->signingKeyRefresher(),
    KeycloakEventHandler::class => static fn(BridgeServices $s): KeycloakEventHandler => $s->eventHandler(),
    WebhookRequestHandler::class => static fn(BridgeServices $s): WebhookRequestHandler
        => $s->webhookRequestHandler(),
    // The catch-up cursor in the bridge's cache, as the Laravel bridge binds it; an app rebinds it to keep its own.
    CatchUpCursorStoreInterface::class => static fn(BridgeServices $s): CatchUpCursorStoreInterface
        => new CacheCatchUpCursorStore($s->cachePool()),
    // With the app's own local users, when it binds them.
    EventsReconciler::class => static fn(BridgeServices $s, ContainerInterface $container): EventsReconciler
        => $s->reconciler(ServicesFactory::optional($container, LocalUserIteratorInterface::class)),
    EventsCatchUp::class => static fn(BridgeServices $s, CatchUpCursorStoreInterface $cursors): EventsCatchUp
        => $s->catchUp($cursors),
    // The last run of the catch-up and the reconcile, in the bridge's cache (TDD-007); an app rebinds it.
    JobStatusStoreInterface::class => static fn(BridgeServices $s): JobStatusStoreInterface
        => new CacheJobStatusStore($s->cachePool()),
    // The app's JobLockInterface, else its yiisoft/mutex, else no lock (the commands and keycloak:check warn).
    JobRunner::class => static fn(
        BridgeServices $s,
        ContainerInterface $container,
        JobStatusStoreInterface $status,
    ): JobRunner => $s->jobRunner(ServicesFactory::jobLock($container), $status),

    // The migration (TDD-010), through the app's MigrationUserSourceInterface.
    UserMigrator::class => static fn(
        BridgeServices $s,
        MigrationUserSourceInterface $source,
        ContainerInterface $container,
        JobStatusStoreInterface $status,
        Settings $settings,
    ): UserMigrator => $s->userMigrator(
        $source,
        ServicesFactory::jobLock($container),
        $settings->migration->lockTtl,
        $status,
    ),
    LegacyCredentialReport::class => static fn(
        BridgeServices $s,
        MigrationUserSourceInterface $source,
    ): LegacyCredentialReport => $s->legacyCredentialReport($source),
    // The forward table on the app's PDO, sealed with migration.forward.secret; an app rebinds the store.
    PasswordForwardStoreInterface::class => ServicesFactory::passwordForwardStore(...),
    PasswordForwarder::class => static fn(BridgeServices $s, PasswordForwardStoreInterface $store): PasswordForwarder
        => $s->passwordForwarder($store),

    IdentityResolver::class => static fn(ContainerInterface $container, Settings $settings): IdentityResolver
        => new IdentityResolver($settings->userMode, $container),
    // The identity goes where yiisoft/auth's Authentication middleware puts it, so code written for it reads it.
    KeycloakAuthenticationMiddleware::class => static fn(
        BridgeServices $s,
        IdentityResolver $identities,
        ResponseFactoryInterface $responses,
        StreamFactoryInterface $streams,
    ): KeycloakAuthenticationMiddleware => new KeycloakAuthenticationMiddleware(
        $s->jwtRequestAuthenticator(),
        $responses,
        $streams,
        $s->config()->exposeInfrastructureFailureStatus,
        $identities->resolve(...),
        Authentication::class,
    ),
    KeycloakAuthenticationMethod::class => static fn(
        BridgeServices $s,
        IdentityResolver $identities,
    ): KeycloakAuthenticationMethod => new KeycloakAuthenticationMethod($s->jwtRequestAuthenticator(), $identities),
    KeycloakWebhookHandler::class => static fn(
        BridgeServices $s,
        ResponseFactoryInterface $responses,
        StreamFactoryInterface $streams,
    ): KeycloakWebhookHandler => new KeycloakWebhookHandler($s->webhookRequestHandler(), $responses, $streams),
];
