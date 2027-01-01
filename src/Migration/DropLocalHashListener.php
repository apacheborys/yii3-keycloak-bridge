<?php

declare(strict_types=1);

namespace Apacheborys\Yii3KeycloakBridge\Migration;

use Apacheborys\KeycloakBridgeCore\Migration\DropLocalPasswordHash;
use Apacheborys\KeycloakBridgeCore\Migration\LocalPasswordHashesInterface;
use Apacheborys\KeycloakPhpClient\Event\UserPasswordChanged;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Every Keycloak password change empties the user's local hash (keycloak-cluster ADR 0020): every login goes through
 * Keycloak. It needs the app's LocalPasswordHashesInterface; without one it does nothing. Registered for
 * yiisoft/yii-event by the package's events config.
 */
final readonly class DropLocalHashListener
{
    public function __construct(private ContainerInterface $container) {}

    public function __invoke(UserPasswordChanged $event): void
    {
        if (!$this->container->has(LocalPasswordHashesInterface::class)) {
            return;
        }

        $hashes = $this->container->get(LocalPasswordHashesInterface::class);
        $logger = $this->container->has(LoggerInterface::class)
            ? $this->container->get(LoggerInterface::class)
            : null;
        if ($hashes instanceof LocalPasswordHashesInterface) {
            new DropLocalPasswordHash(
                $hashes,
                $logger instanceof LoggerInterface ? $logger : new NullLogger(),
            )($event);
        }
    }
}
