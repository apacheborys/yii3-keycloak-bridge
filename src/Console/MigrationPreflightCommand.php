<?php

declare(strict_types=1);

namespace Apacheborys\Yii3KeycloakBridge\Console;

use Apacheborys\KeycloakBridgeCore\Assembly\BridgeServices;
use Apacheborys\KeycloakBridgeCore\Migration\MigrationOptions;
use Apacheborys\KeycloakBridgeCore\Migration\MigrationPreflight;
use Apacheborys\KeycloakBridgeCore\Migration\MigrationReport;
use Apacheborys\KeycloakBridgeCore\Migration\UserMigrator;
use InvalidArgumentException;
use Override;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * The checks before a migration writes anything (keycloak-cluster TDD-010 §4.6): Keycloak readable, the local id
 * attribute declared, a clean dry run of the first batch. The legacy-hash provider and the realm's flags are checked
 * by hand, as the runbook says.
 */
#[AsCommand(name: 'keycloak:migration:preflight', description: 'Check everything a migration needs, writing nothing.')]
final class MigrationPreflightCommand extends MigrationCommand
{
    #[Override]
    protected function configure(): void
    {
        $this
            ->addClassOption()
            ->addOption('batch', null, InputOption::VALUE_REQUIRED, 'Users in the dry run, at most 1000', '100');
    }

    #[Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (!$this->hasSource($output)) {
            return self::FAILURE;
        }

        try {
            $classes = $this->classes($input);
            $batch = min(self::whole($input->getOption('batch'), '--batch'), MigrationOptions::MAX_BATCH);
        } catch (InvalidArgumentException $e) {
            $this->error($output, $e->getMessage());

            return self::INVALID;
        }

        $services = $this->service(BridgeServices::class);
        $migrator = $this->service(UserMigrator::class);
        $passed = true;
        foreach ($classes as $className) {
            $output->writeln($className . ':');
            $checks = $services->migrationPreflight($className)->run(
                static fn(): ?MigrationReport => $migrator->run(
                    new MigrationOptions($className, $batch, $batch, dryRun: true),
                ),
            );
            foreach ($checks as $check) {
                $output->writeln('  ' . $check->line());
            }

            $passed = $passed && MigrationPreflight::passed($checks);
        }

        $output->writeln("Check by hand: the legacy-hash provider and its self-test, and the realm's duplicate "
            . 'emails and brute-force settings.');

        return $passed ? self::SUCCESS : self::FAILURE;
    }
}
