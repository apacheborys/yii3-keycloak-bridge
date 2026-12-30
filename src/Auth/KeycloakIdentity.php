<?php

declare(strict_types=1);

namespace Apacheborys\Yii3KeycloakBridge\Auth;

use Apacheborys\KeycloakBridgeCore\Jwt\AcceptedToken;
use Override;
use Yiisoft\Auth\IdentityInterface;

/**
 * The identity in `security.user: token` mode (TDD-006 §4.4.2): built from the accepted token, with no read of a
 * user store. getId() is the local id from the token (ADR 0003), with the callsign removed.
 */
final readonly class KeycloakIdentity implements IdentityInterface
{
    public function __construct(private AcceptedToken $token) {}

    #[Override]
    public function getId(): string
    {
        return $this->token->getIdentifier();
    }

    /**
     * The Keycloak user id (`sub`).
     */
    public function getSubject(): string
    {
        return $this->token->getSubject();
    }

    /**
     * @return list<string>
     */
    public function getRoles(): array
    {
        return $this->token->getRoles();
    }

    public function hasRole(string $role): bool
    {
        return in_array($role, $this->token->getRoles(), true);
    }

    public function getToken(): AcceptedToken
    {
        return $this->token;
    }
}
