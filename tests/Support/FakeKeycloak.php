<?php

declare(strict_types=1);

namespace Apacheborys\Yii3KeycloakBridge\Tests\Support;

use Closure;
use Nyholm\Psr7\Response;
use OpenSSLAsymmetricKey;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;

/**
 * A PSR-18 client that answers as one Keycloak realm would: the OpenID discovery document, the realm's signing keys,
 * client-credentials tokens, and whatever a test adds with on(). It signs its tokens with its own RSA key, so the
 * client verifies them for real. Every request is recorded.
 */
final class FakeKeycloak implements ClientInterface
{
    public const string BASE_URL = 'http://keycloak.test';
    public const string REALM = 'users';
    public const string ISSUER = self::BASE_URL . '/realms/' . self::REALM;
    public const string AUDIENCE = 'yii3-api';
    public const string KID = 'test-key';

    /** @var list<RequestInterface> */
    public array $requests = [];

    /** @var array<string, Closure(RequestInterface): ResponseInterface> */
    private array $routes = [];

    /** @var ?Closure(RequestInterface): ?ResponseInterface */
    private ?Closure $fallback = null;

    private static ?OpenSSLAsymmetricKey $key = null;

    public function __construct()
    {
        $realm = '/realms/' . self::REALM;
        $this->onJson('GET', $realm . '/.well-known/openid-configuration', [
            'issuer' => self::ISSUER,
            'jwks_uri' => self::ISSUER . '/protocol/openid-connect/certs',
            'token_endpoint' => self::ISSUER . '/protocol/openid-connect/token',
        ]);
        $this->onJson('GET', $realm . '/protocol/openid-connect/certs', ['keys' => [self::jwk(self::key())]]);
        $this->on('POST', $realm . '/protocol/openid-connect/token', static fn(): ResponseInterface => self::json([
            'access_token' => self::token(['typ' => 'Bearer', 'azp' => 'yii3-client']),
            'expires_in' => 300,
            'refresh_expires_in' => 0,
            'token_type' => 'Bearer',
            'not-before-policy' => 0,
            'scope' => 'profile email',
        ]));
    }

    /**
     * Answers METHOD path (without the query) with the closure, replacing any earlier answer.
     *
     * @param Closure(RequestInterface): ResponseInterface $answer
     */
    public function on(string $method, string $path, Closure $answer): self
    {
        $this->routes[$method . ' ' . $path] = $answer;

        return $this;
    }

    /**
     * Answers METHOD path with this JSON.
     *
     * @param array<mixed> $data
     */
    public function onJson(string $method, string $path, array $data): self
    {
        return $this->on($method, $path, static fn(): ResponseInterface => self::json($data));
    }

    /**
     * Asked for any request no on() route answers; null answers 404.
     *
     * @param Closure(RequestInterface): ?ResponseInterface $answer
     */
    public function otherwise(Closure $answer): self
    {
        $this->fallback = $answer;

        return $this;
    }

    public function failWith(string $method, string $path, int $status, string $body = '{}'): self
    {
        return $this->on($method, $path, static fn(): ResponseInterface => self::json($body, $status));
    }

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        $this->requests[] = $request;
        $answer = $this->routes[$request->getMethod() . ' ' . $request->getUri()->getPath()] ?? null;
        $fallback = $this->fallback;
        $response = $answer !== null ? $answer($request) : ($fallback === null ? null : $fallback($request));

        return $response ?? new Response(404, ['Content-Type' => 'application/json'], '{"error":"not found"}');
    }

    /**
     * @return list<RequestInterface>
     */
    public function requestsTo(string $method, string $path): array
    {
        return array_values(array_filter(
            $this->requests,
            static fn(RequestInterface $request): bool => $request->getMethod() === $method
                && $request->getUri()->getPath() === $path,
        ));
    }

    /**
     * @param array<mixed>|string $data
     */
    public static function json(array|string $data, int $status = 200): ResponseInterface
    {
        return new Response(
            $status,
            ['Content-Type' => 'application/json'],
            is_string($data) ? $data : json_encode($data, JSON_THROW_ON_ERROR),
        );
    }

    /**
     * An access token of the realm, signed with this Keycloak's key (or with $key).
     *
     * @param array<string, mixed> $claims merged over the defaults; a null value removes the claim
     */
    public static function token(array $claims = [], ?OpenSSLAsymmetricKey $key = null): string
    {
        $now = time();
        $payload = array_filter([
            'exp' => $now + 3600,
            'iat' => $now - 10,
            'jti' => 'b0b5c1d2-7f0e-4c43-9d0e-3c6a0d5f9e11',
            'iss' => self::ISSUER,
            'aud' => [self::AUDIENCE],
            'sub' => '8fb97efd-f1f8-4728-a8e7-84037d2bc688',
            'typ' => 'Bearer',
            'azp' => 'frontend',
            'realm_access' => ['roles' => ['yii3.ROLE_USER', 'offline_access']],
            'resource_access' => ['account' => ['roles' => ['view-profile']]],
            'scope' => 'openid profile email',
            'acr' => '1',
            'email_verified' => true,
            'preferred_username' => 'ada@example.test',
            'clientHost' => '127.0.0.1',
            'clientAddress' => '127.0.0.1',
            'client_id' => 'frontend',
            ...$claims,
        ], static fn(mixed $value): bool => $value !== null);
        $input = self::encode(json_encode(['alg' => 'RS256', 'typ' => 'JWT', 'kid' => self::KID], JSON_THROW_ON_ERROR))
            . '.' . self::encode(json_encode($payload, JSON_THROW_ON_ERROR));
        if (!openssl_sign($input, $signature, $key ?? self::key(), OPENSSL_ALGO_SHA256) || !is_string($signature)) {
            throw new RuntimeException('Could not sign the test token.');
        }

        return $input . '.' . self::encode($signature);
    }

    public static function newKey(): OpenSSLAsymmetricKey
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        if (!$key instanceof OpenSSLAsymmetricKey) {
            throw new RuntimeException('Could not create a test RSA key.');
        }

        return $key;
    }

    private static function key(): OpenSSLAsymmetricKey
    {
        return self::$key ??= self::newKey();
    }

    /**
     * @return array<string, string>
     */
    private static function jwk(OpenSSLAsymmetricKey $key): array
    {
        $details = openssl_pkey_get_details($key);
        if (!is_array($details) || !is_array($details['rsa'] ?? null)) {
            throw new RuntimeException('Could not read the test RSA key.');
        }

        /** @var array{n: string, e: string} $rsa */
        $rsa = $details['rsa'];

        return [
            'kty' => 'RSA',
            'kid' => self::KID,
            'use' => 'sig',
            'alg' => 'RS256',
            'n' => self::encode($rsa['n']),
            'e' => self::encode($rsa['e']),
        ];
    }

    private static function encode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }
}
