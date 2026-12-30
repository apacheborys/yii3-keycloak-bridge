<?php

declare(strict_types=1);

namespace Apacheborys\Yii3KeycloakBridge\Auth;

use Apacheborys\KeycloakBridgeCore\Jwt\AcceptedToken;
use Apacheborys\Yii3KeycloakBridge\Di\ServicesFactory;
use Apacheborys\Yii3KeycloakBridge\Settings;
use LogicException;
use Psr\Container\ContainerInterface;
use Yiisoft\Auth\IdentityInterface;
use Yiisoft\Auth\IdentityRepositoryInterface;

/**
 * The identity of an accepted token, in the mode of `security.user` (TDD-006 §4.4.2). Null means that the local
 * user does not exist: the middleware answers `local_user_not_found`, the authentication method answers Yii's 401.
 */
final readonly class IdentityResolver
{
    public function __construct(private string $userMode, private ContainerInterface $container) {}

    /**
     * @throws LogicException in repository mode, when the container has no IdentityRepositoryInterface
     */
    public function resolve(AcceptedToken $token): ?IdentityInterface
    {
        if ($this->userMode !== Settings::USER_REPOSITORY) {
            return new KeycloakIdentity($token);
        }

        $repository = ServicesFactory::optional($this->container, IdentityRepositoryInterface::class)
            ?? throw new LogicException(sprintf(
                '%s.security.user is "%s", but the container has no %s.',
                Settings::PARAMS,
                Settings::USER_REPOSITORY,
                IdentityRepositoryInterface::class,
            ));

        return $repository->findIdentity($token->getIdentifier());
    }
}
