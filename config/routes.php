<?php

declare(strict_types=1);

use Apacheborys\KeycloakPsr15\KeycloakWebhookHandler;
use Apacheborys\Yii3KeycloakBridge\Settings;
use Yiisoft\Router\Route\Post;

/*
 * The signed events webhook (TDD-006 §4.4.3), when events.enabled is true. It has no CSRF or authentication
 * middleware: the signature authenticates it.
 */

/** @var array<array-key, mixed> $params */
$bridge = $params[Settings::PARAMS] ?? [];
$events = is_array($bridge) && is_array($bridge['events'] ?? null) ? $bridge['events'] : [];
$path = is_string($events['path'] ?? null) ? $events['path'] : '/keycloak/events';

return ($events['enabled'] ?? false) === true
    ? [new Post($path, name: 'keycloak/events', action: KeycloakWebhookHandler::class)]
    : [];
