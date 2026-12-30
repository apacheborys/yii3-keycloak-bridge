<?php

declare(strict_types=1);

namespace Apacheborys\Yii3KeycloakBridge\Auth;

use Apacheborys\KeycloakBridgeCore\Jwt\JwtAuthenticationFailure;
use Apacheborys\KeycloakBridgeCore\Jwt\JwtRequestAuthenticator;
use Override;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Yiisoft\Auth\AuthenticatorWithChallengeInterface;
use Yiisoft\Auth\IdentityInterface;

/**
 * Keycloak bearer tokens as a yiisoft/auth method, for apps that combine methods in `Composite` (TDD-006 §4.4.2).
 * The identity is the middleware's. A refusal is null, so yiisoft/auth answers its own 401: the reason and the 503
 * of an outage are lost. API routes should use KeycloakAuthenticationMiddleware instead.
 */
final readonly class KeycloakAuthenticationMethod implements AuthenticatorWithChallengeInterface
{
    public function __construct(
        private JwtRequestAuthenticator $authenticator,
        private IdentityResolver $identities,
        private string $realm = 'api',
    ) {}

    #[Override]
    public function authenticate(ServerRequestInterface $request): ?IdentityInterface
    {
        try {
            $token = $this->authenticator->authenticate(
                $request->hasHeader('Authorization') ? $request->getHeaderLine('Authorization') : null,
            );
        } catch (JwtAuthenticationFailure) {
            // The core's authenticator has logged the reason.
            return null;
        }

        return $this->identities->resolve($token);
    }

    #[Override]
    public function challenge(ResponseInterface $response): ResponseInterface
    {
        return $response->withAddedHeader('WWW-Authenticate', sprintf('Bearer realm="%s"', $this->realm));
    }
}
