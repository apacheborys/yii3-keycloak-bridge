<?php

declare(strict_types=1);

namespace Apacheborys\Yii3KeycloakBridge\Export;

use Apacheborys\KeycloakPhpClient\Entity\KeycloakUserInterface;

/**
 * The users `keycloak:users:export` creates in Keycloak (TDD-006 §4.4.5). Yii3 has no standard user store, so the
 * app implements this once, on its ORM, and binds it in DI. `keycloak:check` also reads one user from it.
 */
interface ExportableUserSourceInterface
{
    /**
     * @param class-string $className a class of `user_entities`
     *
     * @return iterable<KeycloakUserInterface> users of $className that have no Keycloak id yet
     */
    public function pending(string $className): iterable;

    /**
     * The user's hash from password_hash() (bcrypt, argon2i, argon2id), or null for a user without a password.
     */
    public function passwordHash(KeycloakUserInterface $user): ?string;

    /**
     * Called after Keycloak created the user, before the next user: a rerun continues where the last run stopped.
     */
    public function markExported(KeycloakUserInterface $user, string $keycloakId): void;
}
