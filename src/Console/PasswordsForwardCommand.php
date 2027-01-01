<?php

declare(strict_types=1);

namespace Apacheborys\Yii3KeycloakBridge\Console;

use Apacheborys\KeycloakBridgeCore\Events\JobRunner;
use Apacheborys\KeycloakBridgeCore\Migration\ForwardRunResult;
use Apacheborys\KeycloakBridgeCore\Migration\PasswordForwarder;
use InvalidArgumentException;
use Override;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Sends the passwords the app changed to Keycloak (keycloak-cluster ADR 0020, TDD-010 §4.4). Run it every minute.
 * One run at a time, under the job lock: two runs could send an older password after a newer one. Exit 1 when a
 * password was refused by Keycloak or given up.
 */
#[AsCommand(name: 'keycloak:passwords:forward', description: 'Send the passwords the app changed to Keycloak.')]
final class PasswordsForwardCommand extends MigrationCommand
{
    public const string JOB = 'password-forward';

    #[Override]
    protected function configure(): void
    {
        $this->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Forwards sent at most in a run', '100');
    }

    #[Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $limit = self::whole($input->getOption('limit'), '--limit');
        } catch (InvalidArgumentException $e) {
            $this->error($output, $e->getMessage());

            return self::INVALID;
        }

        $runner = $this->service(JobRunner::class);
        if (!$runner->hasLock()) {
            $output->writeln('<comment>WARNING</comment> ' . sprintf(JobRunner::NO_LOCK_WARNING, self::JOB));
        }

        $forwarder = $this->service(PasswordForwarder::class);
        $result = new ForwardRunResult();
        $run = $runner->run(self::JOB, 'all', static function () use ($forwarder, $limit, &$result): array {
            $result = $forwarder->sendPending($limit);

            return $result->toCounts();
        });
        if (!$run->ran) {
            $output->writeln('Another run holds the lock; skipped.');

            return self::SUCCESS;
        }

        $output->writeln(implode(', ', array_map(
            static fn(string $name, int $count): string => sprintf('%s %d', $name, $count),
            array_keys($result->toCounts()),
            $result->toCounts(),
        )));

        return $result->rejected === 0 && $result->givenUp === 0 ? self::SUCCESS : self::FAILURE;
    }
}
