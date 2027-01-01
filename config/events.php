<?php

declare(strict_types=1);

use Apacheborys\KeycloakPhpClient\Event\UserPasswordChanged;
use Apacheborys\Yii3KeycloakBridge\Migration\DropLocalHashListener;

/*
 * Listeners for yiisoft/yii-event (keycloak-cluster ADR 0020): every Keycloak password change empties the user's
 * local hash, through the app's LocalPasswordHashesInterface when it binds one. Every login goes through Keycloak.
 */
return [
    UserPasswordChanged::class => [[DropLocalHashListener::class, '__invoke']],
];
