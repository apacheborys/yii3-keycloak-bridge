<?php

declare(strict_types=1);

namespace Apacheborys\Yii3KeycloakBridge\Console;

use Apacheborys\KeycloakBridgeCore\Config\BridgeConfig;
use Apacheborys\KeycloakBridgeCore\Migration\MigrationUserSourceInterface;
use InvalidArgumentException;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * What the migration commands share (keycloak-cluster TDD-010 §4.2): the app's user source, the --class option and
 * the whole-number options.
 */
abstract class MigrationCommand extends KeycloakCommand
{
    protected function addClassOption(): static
    {
        return $this->addOption(
            'class',
            null,
            InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY,
            'A user class (repeatable). Default: every class in user_entities',
        );
    }

    /**
     * False, with the error said, when the app binds no MigrationUserSourceInterface.
     */
    protected function hasSource(OutputInterface $output): bool
    {
        if ($this->container->has(MigrationUserSourceInterface::class)) {
            return true;
        }

        $this->error($output, sprintf(
            'No user source: bind %s to the class that reads and marks your users.',
            MigrationUserSourceInterface::class,
        ));

        return false;
    }

    /**
     * @return list<class-string> the asked classes, or every configured one
     *
     * @throws InvalidArgumentException naming a class that is not configured
     */
    protected function classes(InputInterface $input): array
    {
        $configured = array_keys($this->service(BridgeConfig::class)->userEntities);
        if ($configured === []) {
            throw new InvalidArgumentException('user_entities configures no class.');
        }

        $requested = self::names($input, 'class');
        $unknown = array_diff($requested, $configured);
        if ($unknown !== []) {
            throw new InvalidArgumentException(sprintf(
                'Not configured in user_entities: %s. Configured: %s.',
                implode(', ', $unknown),
                implode(', ', $configured),
            ));
        }

        $classes = [];
        foreach ($configured as $class) {
            if ($requested === [] || in_array($class, $requested, true)) {
                $classes[] = $class;
            }
        }

        return $classes;
    }

    /**
     * @throws InvalidArgumentException when the value is given and is not a positive whole number
     */
    protected static function positive(mixed $value, string $option): ?int
    {
        return $value === null ? null : self::whole($value, $option);
    }

    /**
     * @throws InvalidArgumentException when the value is not a positive whole number
     */
    protected static function whole(mixed $value, string $option): int
    {
        if (!is_string($value) || preg_match('/^[1-9]\d*\z/', $value) !== 1) {
            throw new InvalidArgumentException(sprintf('%s must be a positive whole number.', $option));
        }

        return (int) $value;
    }
}
