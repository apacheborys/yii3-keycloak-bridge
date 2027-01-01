<?php

declare(strict_types=1);

namespace Apacheborys\Yii3KeycloakBridge\Tests\Support;

use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * The users of the fake Keycloak's `users` realm, for the migration: created by POST, found by their local id
 * (`q=attribute:value`), by e-mail or by id, with a password credential of a chosen algorithm.
 */
final class FakeKeycloakUsers
{
    public const string USERS = '/admin/realms/users/users';

    /** @var array<string, array{email: string, localId: string, body: array<string, mixed>}> by Keycloak id */
    public array $users = [];

    /** @var array<string, int> e-mail => the status Keycloak answers its creation with */
    public array $refuse = [];

    /** @var array<string, string> Keycloak id => the algorithm of its password credential */
    public array $algorithms = [];

    public function __construct(private readonly FakeKeycloak $keycloak)
    {
        $keycloak->onJson('GET', '/admin/realms/users/roles', []);
        $keycloak->on('POST', self::USERS, $this->create(...));
        $keycloak->on('GET', self::USERS, $this->search(...));
        $keycloak->otherwise($this->byId(...));
    }

    /**
     * Keycloak holds this user already, under the local id.
     */
    public function add(string $localId, string $email): string
    {
        $id = sprintf('00000000-0000-4000-8000-%012d', count($this->users) + 1);
        $this->users[$id] = ['email' => $email, 'localId' => $localId, 'body' => []];

        return $id;
    }

    public function idOf(string $email): ?string
    {
        foreach ($this->users as $id => $user) {
            if ($user['email'] === $email) {
                return $id;
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed> what the migration sent to create the user
     */
    public function bodyOf(string $email): array
    {
        $id = $this->idOf($email);

        return $id === null ? [] : $this->users[$id]['body'];
    }

    public function posts(): int
    {
        return count($this->keycloak->requestsTo('POST', self::USERS));
    }

    private function create(RequestInterface $request): ResponseInterface
    {
        /** @var array{email: string, attributes?: array<string, list<string>>} $body */
        $body = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);
        $status = $this->refuse[$body['email']] ?? null;
        if ($status !== null) {
            return FakeKeycloak::json(['errorMessage' => 'refused'], $status);
        }

        $attributes = $body['attributes'] ?? [];
        $id = $this->add((string) (reset($attributes)[0] ?? ''), $body['email']);
        $this->users[$id]['body'] = $body;

        return new Response(201, ['Location' => self::USERS . '/' . $id]);
    }

    private function search(RequestInterface $request): ResponseInterface
    {
        parse_str($request->getUri()->getQuery(), $query);
        $q = is_string($query['q'] ?? null) ? $query['q'] : null;
        $email = is_string($query['email'] ?? null) ? $query['email'] : null;
        $found = [];
        foreach ($this->users as $id => $user) {
            $matches = match (true) {
                $q !== null => $user['localId'] === substr($q, (int) strpos($q, ':') + 1),
                $email !== null => $user['email'] === $email,
                default => true,
            };
            if ($matches) {
                $found[] = self::representation($id, $user['email']);
            }
        }

        return FakeKeycloak::json($found);
    }

    private function byId(RequestInterface $request): ?ResponseInterface
    {
        $path = substr($request->getUri()->getPath(), strlen(self::USERS) + 1);
        [$id, $sub] = array_pad(explode('/', $path, 2), 2, null);
        if ($id === null || !isset($this->users[$id])) {
            return null;
        }

        return match ([$request->getMethod(), $sub]) {
            ['GET', null] => FakeKeycloak::json(self::representation($id, $this->users[$id]['email'])),
            ['DELETE', null] => $this->delete($id),
            ['GET', 'credentials'] => FakeKeycloak::json(isset($this->algorithms[$id]) ? [[
                'id' => 'c-' . $id,
                'type' => 'password',
                'credentialData' => json_encode(['algorithm' => $this->algorithms[$id]], JSON_THROW_ON_ERROR),
            ]] : []),
            default => null,
        };
    }

    private function delete(string $id): ResponseInterface
    {
        unset($this->users[$id]);

        return new Response(204);
    }

    /**
     * @return array<string, mixed>
     */
    private static function representation(string $id, string $email): array
    {
        return [
            'id' => $id,
            'username' => $email,
            'email' => $email,
            'createdTimestamp' => 1_766_000_000_000,
            'enabled' => true,
        ];
    }
}
