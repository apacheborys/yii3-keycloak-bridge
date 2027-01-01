<?php

declare(strict_types=1);

namespace Apacheborys\Yii3KeycloakBridge\Tests\Support;

use Apacheborys\KeycloakBridgeCore\Migration\LocalPasswordHashesInterface;
use Apacheborys\KeycloakBridgeCore\Migration\MigrationCandidate;
use Apacheborys\KeycloakBridgeCore\Migration\MigrationUserSourceInterface;
use Apacheborys\KeycloakPhpClient\DTO\PasswordDto;
use InvalidArgumentException;
use Override;

/**
 * The app's users as a Yii3 app binds them for the migration: AppUser objects in memory, by their numeric id.
 */
final class InMemoryMigrationSource implements MigrationUserSourceInterface, LocalPasswordHashesInterface
{
    /** @var array<string, string> user id => the hash the app holds now */
    public array $hashes = [];

    /**
     * @param list<AppUser|AdminUser> $users
     */
    public function __construct(public array $users = [])
    {
        foreach ($users as $user) {
            $this->hashes[$user->id] = $user->passwordHash ?? '';
        }
    }

    #[Override]
    public function pending(string $className, ?string $afterKey, int $batch): iterable
    {
        return $this->read($className, false, $afterKey, $batch);
    }

    #[Override]
    public function countPending(string $className): int
    {
        return count($this->read($className, false, null, PHP_INT_MAX));
    }

    #[Override]
    public function migrated(string $className, ?string $afterKey, int $batch): iterable
    {
        return $this->read($className, true, $afterKey, $batch);
    }

    #[Override]
    public function markMigrated(MigrationCandidate $candidate, string $keycloakId): bool
    {
        $user = $candidate->user;
        if (
            !($user instanceof AppUser || $user instanceof AdminUser)
            || ($this->hashes[$user->id] ?? '') !== ($user->passwordHash ?? '')
        ) {
            return false;
        }

        $user->keycloakId = $keycloakId;

        return true;
    }

    #[Override]
    public function forget(string $keycloakId): bool
    {
        foreach ($this->users as $user) {
            if ($user->keycloakId === $keycloakId) {
                $this->hashes[$user->id] = '';

                return true;
            }
        }

        return false;
    }

    /**
     * @return list<MigrationCandidate>
     */
    private function read(string $className, bool $migrated, ?string $afterKey, int $batch): array
    {
        if ($afterKey === '') {
            throw new InvalidArgumentException('An empty key is no cursor.');
        }

        $users = array_filter(
            $this->users,
            static fn(AppUser|AdminUser $user): bool => $user instanceof $className
                && ($user->keycloakId !== null) === $migrated
                && ($afterKey === null || (int) $user->id > (int) $afterKey),
        );
        usort($users, static fn(AppUser|AdminUser $a, AppUser|AdminUser $b): int => (int) $a->id <=> (int) $b->id);

        return array_map(static function (AppUser|AdminUser $user): MigrationCandidate {
            try {
                return new MigrationCandidate($user, $user->id, PasswordDto::fromPhpHash($user->passwordHash ?? ''));
            } catch (InvalidArgumentException) {
                return new MigrationCandidate($user, $user->id, null, 'the password hash is not bcrypt or argon2');
            }
        }, array_slice($users, 0, $batch));
    }
}
