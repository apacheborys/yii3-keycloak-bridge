<?php

declare(strict_types=1);

namespace Apacheborys\Yii3KeycloakBridge\Tests\Unit;

use Apacheborys\KeycloakBridgeCore\Jwt\AcceptedToken;
use Apacheborys\Yii3KeycloakBridge\Auth\IdentityResolver;
use Apacheborys\Yii3KeycloakBridge\Auth\KeycloakIdentity;
use Apacheborys\Yii3KeycloakBridge\Settings;
use LogicException;
use PHPUnit\Framework\TestCase;
use stdClass;
use Yiisoft\Auth\IdentityRepositoryInterface;
use Yiisoft\Test\Support\Container\SimpleContainer;

final class IdentityResolverTest extends TestCase
{
    public function testAnyModeOtherThanRepositoryBuildsTheIdentityFromTheToken(): void
    {
        $resolver = new IdentityResolver(Settings::USER_TOKEN, new SimpleContainer());

        self::assertInstanceOf(KeycloakIdentity::class, $resolver->resolve(self::token()));
    }

    public function testRefusesARepositoryOfTheWrongType(): void
    {
        $resolver = new IdentityResolver(
            Settings::USER_REPOSITORY,
            new SimpleContainer([IdentityRepositoryInterface::class => new stdClass()]),
        );

        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIs(
            'The container gives a stdClass for ' . IdentityRepositoryInterface::class . '.',
        );

        $resolver->resolve(self::token());
    }

    private static function token(): AcceptedToken
    {
        $reflection = new \ReflectionClass(AcceptedToken::class);

        return $reflection->newInstanceWithoutConstructor();
    }
}
