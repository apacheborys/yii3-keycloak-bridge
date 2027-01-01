<?php

declare(strict_types=1);

namespace Apacheborys\Yii3KeycloakBridge\Tests\Integration;

use Apacheborys\KeycloakBridgeCore\Events\WebhookRequestHandler;
use Apacheborys\KeycloakPhpClient\Event\KeycloakEvent;
use Apacheborys\KeycloakPsr15\KeycloakWebhookHandler;
use Apacheborys\Yii3KeycloakBridge\Settings;
use Apacheborys\Yii3KeycloakBridge\Tests\Support\App;
use Nyholm\Psr7\ServerRequest;
use Nyholm\Psr7\Stream;
use PHPUnit\Framework\TestCase;
use Psr\SimpleCache\CacheInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Yiisoft\Router\Route;

/**
 * What yiisoft/config merges into the app (TDD-006 §4.4.1, §4.4.3, §4.4.4): the params with the commands, the DI
 * definitions, and the webhook route.
 */
final class ConfigPluginTest extends TestCase
{
    public function testTheComposerExtraNamesTheConfigFiles(): void
    {
        $composer = json_decode(
            (string) file_get_contents(__DIR__ . '/../../composer.json'),
            true,
            flags: JSON_THROW_ON_ERROR,
        );
        self::assertIsArray($composer);
        self::assertIsArray($composer['extra'] ?? null);

        self::assertSame(
            [
                'di' => 'config/di.php',
                'events' => 'config/events.php',
                'params' => 'config/params.php',
                'routes' => 'config/routes.php',
            ],
            $composer['extra']['config-plugin'] ?? null,
        );
    }

    public function testTheParamsRegisterTheElevenCommandsUnderTheirNames(): void
    {
        $commands = App::commands();

        self::assertSame([
            'keycloak:bootstrap',
            'keycloak:check',
            'keycloak:signing-keys:refresh',
            'keycloak:users:export',
            'keycloak:users:migrate',
            'keycloak:migration:preflight',
            'keycloak:users:legacy-report',
            'keycloak:passwords:forward',
            'keycloak:events:catch-up',
            'keycloak:events:reconcile',
            'keycloak:events:status',
        ], array_keys($commands));
        foreach ($commands as $name => $class) {
            self::assertTrue(is_subclass_of($class, Command::class), $class);
            $attribute = new \ReflectionClass($class)->getAttributes(AsCommand::class)[0] ?? null;
            self::assertSame($name, $attribute?->newInstance()->name);
        }
    }

    public function testTheDefaultParamsNeedOnlyTheAppsValues(): void
    {
        $settings = Settings::fromParams(new App()->bridgeParams());

        self::assertSame(Settings::USER_TOKEN, $settings->userMode);
        self::assertSame(CacheInterface::class, $settings->cache);
        self::assertSame('yii3', $settings->config->callsign);
        self::assertSame(10.0, $settings->config->httpTimeout);
        self::assertFalse($settings->config->catchUpEnabled);
    }

    public function testTheWebhookRouteFollowsEventsEnabled(): void
    {
        self::assertSame([], new App(['events' => ['enabled' => false]])->routes());

        $routes = new App(['events' => ['path' => '/hooks/keycloak']])->routes();

        self::assertCount(1, $routes);
        $route = $routes[0];
        self::assertInstanceOf(Route::class, $route);
        self::assertSame(['POST'], $route->getData('methods'));
        self::assertSame('/hooks/keycloak', $route->getData('pattern'));
        self::assertSame('keycloak/events', $route->getData('name'));
    }

    public function testTheWebhookDispatchesASignedEvent(): void
    {
        $app = new App();
        $handler = $app->container()->get(KeycloakWebhookHandler::class);
        self::assertInstanceOf(KeycloakWebhookHandler::class, $handler);
        $body = (string) json_encode([
            'specversion' => '1',
            'id' => 'e-1',
            'type' => 'user.created',
            'source' => 'keycloak',
            'realm' => 'users',
            'occurredAt' => '2026-12-27T10:00:00.000Z',
            'userId' => 'u-1',
            'origin' => ['kind' => 'admin', 'keycloakType' => 'CREATE:USER'],
        ]);
        $time = time();
        $request = new ServerRequest('POST', '/keycloak/events', [
            'Content-Length' => (string) strlen($body),
            WebhookRequestHandler::SIGNATURE_HEADER => sprintf(
                't=%d,v1=%s',
                $time,
                hash_hmac('sha256', $time . '.' . $body, App::SECRET),
            ),
        ], $body);

        $first = $handler->handle($request);
        $again = $handler->handle($request->withBody(Stream::create($body)));

        self::assertSame(200, $first->getStatusCode());
        self::assertSame('{"status":"dispatched"}', (string) $first->getBody());
        self::assertSame('{"status":"duplicate"}', (string) $again->getBody());
        self::assertCount(1, $app->dispatcher->getEvents());
        self::assertInstanceOf(KeycloakEvent::class, $app->dispatcher->getEvents()[0]);
        self::assertNotSame([], $app->cache->getValues(), "The event id is kept in the app's PSR-16 cache.");
    }

    public function testAWrongSignatureIsRefused(): void
    {
        $handler = new App()->container()->get(KeycloakWebhookHandler::class);
        self::assertInstanceOf(KeycloakWebhookHandler::class, $handler);

        $response = $handler->handle(new ServerRequest('POST', '/keycloak/events', [
            WebhookRequestHandler::SIGNATURE_HEADER => 't=1,v1=00',
        ], '{}'));

        self::assertSame(401, $response->getStatusCode());
    }
}
