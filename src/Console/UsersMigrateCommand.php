<?php

declare(strict_types=1);

namespace Apacheborys\Yii3KeycloakBridge\Console;

use Apacheborys\KeycloakBridgeCore\Events\JobRunner;
use Apacheborys\KeycloakBridgeCore\Migration\MigrationOptions;
use Apacheborys\KeycloakBridgeCore\Migration\MigrationProgress;
use Apacheborys\KeycloakBridgeCore\Migration\MigrationReportWriter;
use Apacheborys\KeycloakBridgeCore\Migration\MigrationResult;
use Apacheborys\KeycloakBridgeCore\Migration\UserMigrator;
use InvalidArgumentException;
use Override;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Moves the app's users into Keycloak (keycloak-cluster ADR 0019, TDD-010 §4.2), through the app's
 * MigrationUserSourceInterface: links those Keycloak has under the local id, creates the others with their hash or
 * with UPDATE_PASSWORD, and marks each as migrated. A re-run resumes. Exit 0 only when no user is a conflict or
 * failed.
 */
#[AsCommand(name: 'keycloak:users:migrate', description: "Move the app's users into Keycloak.")]
final class UsersMigrateCommand extends MigrationCommand
{
    #[Override]
    protected function configure(): void
    {
        $this
            ->addClassOption()
            ->addOption('batch', null, InputOption::VALUE_REQUIRED, 'Users read at a time (1 to 1000)', '100')
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Stop after this many users of each class')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Look up and report, write nothing')
            ->addOption('after', null, InputOption::VALUE_REQUIRED, 'Start after this key (skip reported conflicts)')
            ->addOption('verify', null, InputOption::VALUE_NONE, 'Also read back the users that have a Keycloak id')
            ->addOption('report', null, InputOption::VALUE_REQUIRED, 'Write one line per user to this .jsonl or .csv')
            ->addOption(
                'refuse-without-hash',
                null,
                InputOption::VALUE_NONE,
                'Refuse a user without a bcrypt or argon2 hash, instead of creating it with UPDATE_PASSWORD',
            )
            ->addOption('concurrency', null, InputOption::VALUE_REQUIRED, 'Requests at a time: only 1 for now', '1');
    }

    #[Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if ($input->getOption('concurrency') !== '1') {
            $this->error($output, '--concurrency: only 1. More needs an asynchronous HTTP client, which the Keycloak '
                . 'client does not use yet.');

            return self::INVALID;
        }

        if (!$this->hasSource($output)) {
            return self::FAILURE;
        }

        try {
            $batch = self::whole($input->getOption('batch'), '--batch');
            $limit = self::positive($input->getOption('limit'), '--limit');
            $after = $input->getOption('after');
            $options = array_map(static fn(string $className): MigrationOptions => new MigrationOptions(
                $className,
                $batch,
                $limit,
                $input->getOption('dry-run') === true,
                is_string($after) && $after !== '' ? $after : null,
                $input->getOption('verify') === true,
                $input->getOption('refuse-without-hash') === true,
            ), $this->classes($input));
        } catch (InvalidArgumentException $e) {
            $this->error($output, $e->getMessage());

            return self::INVALID;
        }

        $writer = null;
        $path = $input->getOption('report');
        if (is_string($path) && $path !== '') {
            $stream = @fopen($path, 'w');
            if ($stream === false) {
                $this->error($output, sprintf('--report: %s cannot be written.', $path));

                return self::FAILURE;
            }

            $writer = MigrationReportWriter::open($stream, MigrationReportWriter::formatOf($path));
        }

        if (!$this->service(JobRunner::class)->hasLock()) {
            $output->writeln('<comment>WARNING</comment> ' . sprintf(JobRunner::NO_LOCK_WARNING, JobRunner::MIGRATION));
        }

        $migrator = $this->service(UserMigrator::class);
        $clean = true;
        foreach ($options as $option) {
            $output->writeln(sprintf('%s%s:', $option->className, $option->dryRun ? ' (dry run)' : ''));
            $report = $migrator->run(
                $option,
                $writer === null ? null : static function (MigrationResult $result) use ($writer): void {
                    $writer->write($result);
                },
                static function (MigrationProgress $progress) use ($output): void {
                    $output->writeln('  ' . $progress->line());
                },
            );
            if ($report === null) {
                $output->writeln('  Another migration of the class is running: skipped.');
                $clean = false;

                continue;
            }

            $output->writeln('  ' . $report->summary());
            $clean = $clean && $report->isClean();
        }

        return $clean ? self::SUCCESS : self::FAILURE;
    }
}
