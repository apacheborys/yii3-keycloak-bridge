<?php

declare(strict_types=1);

namespace Apacheborys\Yii3KeycloakBridge\Tests\Support;

use Apacheborys\KeycloakPhpClient\Entity\KeycloakUserInterface;
use Apacheborys\Yii3KeycloakBridge\Export\ExportableUserSourceInterface;
use Override;

/**
 * The app's user store, as the README's example: pending users are those without a Keycloak id.
 */
final class InMemoryUserSource implements ExportableUserSourceInterface
{
    /** @var list<string> the classes asked for */
    public array $asked = [];

    /**
     * @param list<AppUser> $users
     */
    public function __construct(public array $users = []) {}

    #[Override]
    public function pending(string $className): iterable
    {
        $this->asked[] = $className;
        foreach ($this->users as $user) {
            if ($user instanceof $className && $user->keycloakId === null) {
                yield $user;
            }
        }
    }

    #[Override]
    public function passwordHash(KeycloakUserInterface $user): ?string
    {
        return $user instanceof AppUser ? $user->passwordHash : null;
    }

    #[Override]
    public function markExported(KeycloakUserInterface $user, string $keycloakId): void
    {
        if ($user instanceof AppUser) {
            $user->keycloakId = $keycloakId;
        }
    }
}
