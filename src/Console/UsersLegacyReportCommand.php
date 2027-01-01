<?php

declare(strict_types=1);

namespace Apacheborys\Yii3KeycloakBridge\Console;

use Apacheborys\KeycloakBridgeCore\Migration\LegacyCredentialReport;
use InvalidArgumentException;
use Override;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Counts the migrated users by the algorithm of their Keycloak password (keycloak-cluster TDD-010 §4.5). A legacy one
 * means the user has not logged in to Keycloak since the export. Exit 0 when none is left and every user was read:
 * then the legacy-hash provider can go.
 */
#[AsCommand(
    name: 'keycloak:users:legacy-report',
    description: 'Count the migrated users still on a legacy password hash in Keycloak.',
)]
final class UsersLegacyReportCommand extends MigrationCommand
{
    #[Override]
    protected function configure(): void
    {
        $this
            ->addClassOption()
            ->addOption('batch', null, InputOption::VALUE_REQUIRED, 'Users read at a time', '100')
            ->addOption('list', null, InputOption::VALUE_NONE, 'Print each user still on a legacy hash');
    }

    #[Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (!$this->hasSource($output)) {
            return self::FAILURE;
        }

        try {
            $classes = $this->classes($input);
            $batch = self::whole($input->getOption('batch'), '--batch');
        } catch (InvalidArgumentException $e) {
            $this->error($output, $e->getMessage());

            return self::INVALID;
        }

        $onLegacy = $input->getOption('list') === true
            ? static function (string $key, string $keycloakId, string $algorithm) use ($output): void {
                $output->writeln(sprintf('  %s %s %s', $key, $keycloakId, $algorithm));
            }
        : null;
        $report = $this->service(LegacyCredentialReport::class);
        $done = true;
        foreach ($classes as $className) {
            $output->writeln($className . ':');
            $result = $report->run($className, $batch, $onLegacy);
            $output->writeln('  ' . implode(', ', array_map(
                static fn(string $name, int $count): string => sprintf('%s %d', $name, $count),
                array_keys($result->toCounts()),
                $result->toCounts(),
            )));
            foreach ($result->byAlgorithm as $algorithm => $count) {
                $output->writeln(sprintf('  %s: %d', $algorithm, $count));
            }

            $done = $done && $result->isDone();
        }

        return $done ? self::SUCCESS : self::FAILURE;
    }
}
