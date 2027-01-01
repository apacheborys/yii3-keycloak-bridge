<?php

declare(strict_types=1);

namespace Apacheborys\Yii3KeycloakBridge\Console;

use Apacheborys\KeycloakBridgeCore\Config\BridgeConfig;
use Apacheborys\KeycloakPhpClient\DTO\PasswordDto;
use Apacheborys\KeycloakPhpClient\Entity\KeycloakUserInterface;
use Apacheborys\KeycloakPhpClient\Service\KeycloakServiceInterface;
use Apacheborys\Yii3KeycloakBridge\Export\ExportableUserSourceInterface;
use InvalidArgumentException;
use Override;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * Creates the users the app's ExportableUserSourceInterface reports as pending in Keycloak, with their password
 * hash (TDD-006 §4.4.5). bcrypt, argon2i and argon2id hashes are sent as they are, and the user's first login in
 * Keycloak checks the original password. Any other hash is refused for that user and reported. markExported() is
 * called after each user, so a rerun continues where the last run stopped. Output and exit codes are the Laravel
 * bridge's.
 */
#[AsCommand(
    name: 'keycloak:users:export',
    description: 'Create the local users that have no Keycloak id yet in Keycloak, with their hashes.',
)]
final class ExportUsersCommand extends KeycloakCommand
{
    #[Override]
    protected function configure(): void
    {
        $this
            ->addOption(
                'class',
                null,
                InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY,
                'User class to export (repeatable). Default: every class in user_entities',
            )
            ->addOption(
                'dry-run',
                null,
                InputOption::VALUE_NONE,
                'Report what would be exported, without calling Keycloak',
            );
    }

    #[Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $output->writeln('<comment>WARNING</comment> keycloak:users:export is deprecated and goes in 0.4: bind '
            . 'MigrationUserSourceInterface and run keycloak:users:migrate.');
        if (!$this->container->has(ExportableUserSourceInterface::class)) {
            $this->error($output, sprintf(
                'No user source: bind %s to the class that reads your users.',
                ExportableUserSourceInterface::class,
            ));

            return self::FAILURE;
        }

        $configured = array_keys($this->service(BridgeConfig::class)->userEntities);
        $requested = self::names($input, 'class');
        $unknown = array_diff($requested, $configured);
        if ($configured === [] || $unknown !== []) {
            $this->error($output, sprintf(
                'Not configured in user_entities: %s. Configured: %s.',
                $configured === [] ? 'any class' : implode(', ', $unknown),
                $configured === [] ? 'none' : implode(', ', $configured),
            ));

            return self::FAILURE;
        }

        $source = $this->service(ExportableUserSourceInterface::class);
        $keycloak = $this->service(KeycloakServiceInterface::class);
        $dryRun = $input->getOption('dry-run') === true;
        $totals = ['exported' => 0, 'refused' => 0, 'failed' => 0];
        /** @var list<class-string> $classes */
        $classes = $requested !== [] ? $requested : $configured;
        foreach ($classes as $class) {
            foreach ($source->pending($class) as $user) {
                ++$totals[$this->export($user, $source, $keycloak, $dryRun, $output)];
            }
        }

        $output->writeln(sprintf(
            '%s: %d exported, %d refused (unsupported hash), %d failed.',
            $dryRun ? 'Dry run' : 'Done',
            $totals['exported'],
            $totals['refused'],
            $totals['failed'],
        ));

        return $totals['refused'] + $totals['failed'] === 0 ? self::SUCCESS : self::FAILURE;
    }

    /**
     * @return 'exported'|'refused'|'failed'
     */
    private function export(
        KeycloakUserInterface $user,
        ExportableUserSourceInterface $source,
        KeycloakServiceInterface $keycloak,
        bool $dryRun,
        OutputInterface $output,
    ): string {
        $id = $user->getId();
        $label = sprintf('%s #%s', $user::class, is_object($id) ? $id->toString() : $id);

        try {
            $password = PasswordDto::fromPhpHash($source->passwordHash($user) ?? '');
        } catch (InvalidArgumentException) {
            $output->writeln(sprintf(
                '<comment>REFUSED</comment> %s: the password hash is not bcrypt or argon2.',
                $label,
            ));

            return 'refused';
        }

        if ($dryRun) {
            $output->writeln(sprintf('<info>WOULD EXPORT</info> %s', $label));

            return 'exported';
        }

        try {
            $source->markExported($user, $keycloak->createUser($user, $password)->getId()->toString());
        } catch (Throwable $exception) {
            $output->writeln(sprintf('<error>FAILED</error> %s: %s', $label, $exception->getMessage()));

            return 'failed';
        }

        $output->writeln(sprintf('<info>OK</info>     %s', $label));

        return 'exported';
    }
}
