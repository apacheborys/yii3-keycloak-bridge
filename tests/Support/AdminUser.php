<?php

declare(strict_types=1);

namespace Apacheborys\Yii3KeycloakBridge\Tests\Support;

use Apacheborys\KeycloakPhpClient\Entity\KeycloakUserInterface;
use DateTimeImmutable;
use DateTimeInterface;
use Override;

/**
 * A user of the app: the id is the local id the token carries (`yii3.<id>`).
 */
final class AdminUser implements KeycloakUserInterface
{
    public ?string $keycloakId = null;

    public function __construct(public readonly string $id = '42', public readonly ?string $passwordHash = null) {}

    #[Override]
    public function getId(): string
    {
        return $this->id;
    }

    #[Override]
    public function getKeycloakId(): ?string
    {
        return $this->keycloakId;
    }

    #[Override]
    public function getUsername(): string
    {
        return 'admin-' . $this->id;
    }

    #[Override]
    public function getEmail(): string
    {
        return 'admin-' . $this->id . '@app.test';
    }

    #[Override]
    public function isEmailVerified(): bool
    {
        return true;
    }

    #[Override]
    public function getFirstName(): string
    {
        return 'App';
    }

    #[Override]
    public function getLastName(): string
    {
        return 'User';
    }

    #[Override]
    public function getRoles(): array
    {
        return [];
    }

    #[Override]
    public function getCreatedAt(): DateTimeInterface
    {
        return new DateTimeImmutable('2026-12-29T00:00:00Z');
    }

    #[Override]
    public function isEnabled(): bool
    {
        return true;
    }
}
