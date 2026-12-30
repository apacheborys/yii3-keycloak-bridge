<?php

declare(strict_types=1);

namespace Apacheborys\Yii3KeycloakBridge\Tests\Integration;

use Apacheborys\KeycloakBridgeCore\Jwt\AcceptedToken;
use Apacheborys\KeycloakPsr15\KeycloakAuthenticationMiddleware;
use Apacheborys\Yii3KeycloakBridge\Auth\KeycloakAuthenticationMethod;
use Apacheborys\Yii3KeycloakBridge\Auth\KeycloakIdentity;
use Apacheborys\Yii3KeycloakBridge\Tests\Support\App;
use Apacheborys\Yii3KeycloakBridge\Tests\Support\FakeKeycloak;
use LogicException;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Yiisoft\Auth\IdentityInterface;
use Yiisoft\Auth\IdentityRepositoryInterface;
use Yiisoft\Auth\Method\Composite;
use Yiisoft\Auth\Middleware\Authentication;
use Yiisoft\Di\BuildingException;

/**
 * The middleware and the yiisoft/auth method, built by yiisoft/di from the package's definitions (TDD-006 §4.4.2),
 * against a fake Keycloak that signs real tokens.
 */
final class AuthenticationTest extends TestCase
{
    public function testTokenModeGivesAKeycloakIdentityWhereYiisoftAuthPutsIt(): void
    {
        $handler = self::handler();

        $response = self::middleware(new App())->process(self::request(self::token('42')), $handler);

        self::assertSame(200, $response->getStatusCode());
        $identity = $handler->request?->getAttribute(Authentication::class);
        self::assertInstanceOf(KeycloakIdentity::class, $identity);
        self::assertSame('42', $identity->getId());
        self::assertSame('8fb97efd-f1f8-4728-a8e7-84037d2bc688', $identity->getSubject());
        self::assertTrue($identity->hasRole('yii3.ROLE_USER'));
        self::assertFalse($identity->hasRole('ROLE_ADMIN'));
        self::assertContains('offline_access', $identity->getRoles());
        self::assertSame('42', $identity->getToken()->getIdentifier());
        self::assertInstanceOf(AcceptedToken::class, $handler->request?->getAttribute(AcceptedToken::class));
    }

    public function testARefusalAnswersTheReason(): void
    {
        $handler = self::handler();

        $response = self::middleware(new App())->process(
            new ServerRequest('GET', '/me', ['Authorization' => 'Bearer not-a-jwt']),
            $handler,
        );

        self::assertNull($handler->request);
        self::assertSame(401, $response->getStatusCode());
        self::assertSame(
            '{"message":"Authentication failed.","reason":"malformed_token"}',
            (string) $response->getBody(),
        );
    }

    public function testARequestWithoutATokenIsAskedToAuthenticateAsInTheOtherApps(): void
    {
        $handler = self::handler();

        $response = self::middleware(new App())->process(new ServerRequest('GET', '/me'), $handler);

        self::assertNull($handler->request);
        self::assertSame(401, $response->getStatusCode());
        self::assertSame('{"message":"Authentication required."}', (string) $response->getBody());
    }

    public function testAKeycloakThatCannotGiveTheKeysRefusesTheToken(): void
    {
        $app = new App();
        $app->keycloak->failWith('GET', '/realms/users/.well-known/openid-configuration', 503);

        $response = self::middleware($app)->process(self::request(self::token('1')), self::handler());

        self::assertSame(401, $response->getStatusCode());
        self::assertStringContainsString('"reason":"token_validation_failed"', (string) $response->getBody());
    }

    public function testTheExposureFlagIsPassed(): void
    {
        $app = new App(['security' => ['expose_infrastructure_failure_status' => false]]);

        $middleware = self::middleware($app);

        self::assertSame(401, $middleware->process(new ServerRequest('GET', '/'), self::handler())->getStatusCode());
    }

    public function testRepositoryModeLoadsTheAppsIdentity(): void
    {
        $repository = self::repository(['42']);
        $app = new App(['security' => ['user' => 'repository']], [IdentityRepositoryInterface::class => $repository]);
        $handler = self::handler();

        self::middleware($app)->process(self::request(self::token('42')), $handler);

        $identity = $handler->request?->getAttribute(Authentication::class);
        self::assertInstanceOf(IdentityInterface::class, $identity);
        self::assertNotInstanceOf(KeycloakIdentity::class, $identity);
        self::assertSame('42', $identity->getId());
    }

    public function testRepositoryModeRefusesAnUnknownLocalUser(): void
    {
        $app = new App(
            ['security' => ['user' => 'repository']],
            [IdentityRepositoryInterface::class => self::repository([])],
        );
        $handler = self::handler();

        $response = self::middleware($app)->process(self::request(self::token('7')), $handler);

        self::assertNull($handler->request);
        self::assertSame(401, $response->getStatusCode());
        self::assertSame(
            '{"message":"Authentication failed.","reason":"local_user_not_found"}',
            (string) $response->getBody(),
        );
    }

    public function testRepositoryModeNeedsARepository(): void
    {
        $app = new App(['security' => ['user' => 'repository']]);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIs(
            'apacheborys/yii3-keycloak-bridge.security.user is "repository", but the container has no '
            . IdentityRepositoryInterface::class . '.',
        );

        self::middleware($app)->process(self::request(self::token('42')), self::handler());
    }

    public function testAnUnknownUserModeIsRefusedNamingTheKey(): void
    {
        $container = new App(['security' => ['user' => 'session']])->container();

        try {
            $container->get(KeycloakAuthenticationMiddleware::class);
            self::fail('The mode was accepted.');
        } catch (BuildingException $exception) {
            self::assertStringContainsString(
                'apacheborys/yii3-keycloak-bridge.security.user must be "token" or "repository", "session" given.',
                $exception->getMessage(),
            );
        }
    }

    public function testTheMethodGivesTheSameIdentityInComposite(): void
    {
        $method = new App()->container()->get(KeycloakAuthenticationMethod::class);
        self::assertInstanceOf(KeycloakAuthenticationMethod::class, $method);

        $identity = new Composite([$method])->authenticate(self::request(self::token('42')));

        self::assertInstanceOf(KeycloakIdentity::class, $identity);
        self::assertSame('42', $identity->getId());
    }

    public function testTheMethodRefusesWithNullAndChallengesWithBearer(): void
    {
        $method = new App()->container()->get(KeycloakAuthenticationMethod::class);
        self::assertInstanceOf(KeycloakAuthenticationMethod::class, $method);

        self::assertNull($method->authenticate(new ServerRequest('GET', '/')));
        self::assertNull($method->authenticate(self::request('not-a-token')));
        self::assertSame(
            ['Bearer realm="api"'],
            $method->challenge(new Psr17Factory()->createResponse(401))->getHeader('WWW-Authenticate'),
        );
    }

    private static function middleware(App $app): KeycloakAuthenticationMiddleware
    {
        $middleware = $app->container()->get(KeycloakAuthenticationMiddleware::class);
        self::assertInstanceOf(KeycloakAuthenticationMiddleware::class, $middleware);

        return $middleware;
    }

    private static function token(string $localId): string
    {
        return FakeKeycloak::token(['external_user_id' => 'yii3.' . $localId]);
    }

    private static function request(string $token): ServerRequestInterface
    {
        return new ServerRequest('GET', '/me', ['Authorization' => 'Bearer ' . $token]);
    }

    /**
     * @param list<string> $ids the local users that exist
     */
    private static function repository(array $ids): IdentityRepositoryInterface
    {
        return new readonly class ($ids) implements IdentityRepositoryInterface {
            /**
             * @param list<string> $ids
             */
            public function __construct(private array $ids) {}

            public function findIdentity(string $id): ?IdentityInterface
            {
                if (!in_array($id, $this->ids, true)) {
                    return null;
                }

                return new readonly class ($id) implements IdentityInterface {
                    public function __construct(private string $id) {}

                    public function getId(): string
                    {
                        return $this->id;
                    }
                };
            }
        };
    }

    /**
     * @return RequestHandlerInterface&object{request: ?ServerRequestInterface}
     */
    private static function handler(): RequestHandlerInterface
    {
        return new class implements RequestHandlerInterface {
            public ?ServerRequestInterface $request = null;

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                $this->request = $request;

                return new Psr17Factory()->createResponse(200);
            }
        };
    }
}
