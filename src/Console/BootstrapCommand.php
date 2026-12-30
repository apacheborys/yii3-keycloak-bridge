<?php

declare(strict_types=1);

namespace Apacheborys\Yii3KeycloakBridge\Console;

use Apacheborys\KeycloakBridgeCore\Bootstrap\KeycloakBootstrapper;
use Override;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * The core bootstrapper for each configured user class: creates or reconciles the Keycloak user-profile
 * attributes and JWT mappers, as `keycloak:bootstrap` of the Symfony bundle and the Laravel bridge.
 */
#[AsCommand(
    name: 'keycloak:bootstrap',
    description: 'Create or reconcile the Keycloak attributes and JWT mappers of the configured user classes.',
)]
final class BootstrapCommand extends KeycloakCommand
{
    #[Override]
    protected function configure(): void
    {
        $this->addOption(
            'class',
            null,
            InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY,
            'User class to bootstrap (repeatable). Default: every class in user_entities',
        );
    }

    #[Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $bootstrapper = $this->service(KeycloakBootstrapper::class);
        $configured = $bootstrapper->userEntityClasses();
        if ($configured === []) {
            $this->error($output, 'No user class to bootstrap: user_entities is empty.');

            return self::FAILURE;
        }

        $requested = self::names($input, 'class');
        $unknown = array_diff($requested, $configured);
        if ($unknown !== []) {
            $this->error($output, sprintf(
                'Not configured in user_entities: %s. Configured: %s.',
                implode(', ', $unknown),
                implode(', ', $configured),
            ));

            return self::FAILURE;
        }

        /** @var list<class-string> $classes */
        $classes = $requested !== [] ? $requested : $configured;
        $failed = false;
        foreach ($classes as $class) {
            try {
                $bootstrapper->bootstrap($class);
                $output->writeln(sprintf('<info>OK</info>     %s', $class));
            } catch (Throwable $exception) {
                $failed = true;
                $output->writeln(sprintf('<error>FAILED</error> %s: %s', $class, $exception->getMessage()));
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
