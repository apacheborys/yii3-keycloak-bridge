<?php

declare(strict_types=1);

namespace Apacheborys\Yii3KeycloakBridge\Tests\Fitness;

use PHPUnit\Framework\TestCase;

/**
 * keycloak-cluster TDD-006 §6: PSR-16 goes through the client, not symfony/cache (fitness function 4), and the
 * bridge holds no copy of a core or middleware class (fitness function 2, which the stand also checks).
 */
final class DependenciesTest extends TestCase
{
    public function testRequiresNoOtherFrameworkAndNoSymfonyCache(): void
    {
        $composer = json_decode(
            (string) file_get_contents(__DIR__ . '/../../composer.json'),
            true,
            flags: JSON_THROW_ON_ERROR,
        );
        self::assertIsArray($composer);
        $require = $composer['require'] ?? null;
        self::assertIsArray($require);

        self::assertSame(
            [],
            preg_grep(
                '#^(symfony/(?!console$)|illuminate/|laravel/|laminas/|mezzio/|slim/|doctrine/)#',
                array_keys($require),
            ),
        );
    }

    public function testHoldsNoCopyOfACoreOrMiddlewareClass(): void
    {
        $ours = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(__DIR__ . '/../../src')) as $file) {
            if ($file instanceof \SplFileInfo && $file->getExtension() === 'php') {
                $ours[] = $file->getBasename('.php');
            }
        }

        $theirs = [];
        foreach (['keycloak-bridge-core', 'keycloak-psr15-middleware'] as $package) {
            $directory = __DIR__ . '/../../vendor/apacheborys/' . $package . '/src';
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory)) as $file) {
                if ($file instanceof \SplFileInfo && $file->getExtension() === 'php') {
                    $theirs[] = $file->getBasename('.php');
                }
            }
        }

        self::assertSame([], array_values(array_intersect($ours, $theirs)));
    }
}
