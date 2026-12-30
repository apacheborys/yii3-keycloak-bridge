<?php

declare(strict_types=1);

namespace Apacheborys\Yii3KeycloakBridge\Console;

use Apacheborys\KeycloakBridgeCore\Config\BridgeConfig;
use Apacheborys\KeycloakBridgeCore\Events\JobReport;
use Apacheborys\KeycloakBridgeCore\Events\JobRunner;
use DateTimeImmutable;
use InvalidArgumentException;
use Override;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Says when the catch-up or the reconcile last succeeded, for monitoring (keycloak-cluster TDD-007 §4.3), as the
 * Laravel bridge's command. Exit 1 when no run succeeded within --max-age. It reads only the cache.
 */
#[AsCommand(
    name: 'keycloak:events:status',
    description: 'Say when the Keycloak catch-up or reconcile last succeeded; exit 1 if too long ago.',
)]
final class EventsStatusCommand extends KeycloakCommand
{
    #[Override]
    protected function configure(): void
    {
        $this
            ->addOption('job', null, InputOption::VALUE_REQUIRED, 'catch-up or reconcile', JobRunner::CATCH_UP)
            ->addOption(
                'realm',
                null,
                InputOption::VALUE_REQUIRED,
                "Default: the job's realm (events.catch_up.realm or events.reconcile.realm), else client_realm",
            )
            ->addOption(
                'max-age',
                null,
                InputOption::VALUE_REQUIRED,
                'How old the last success may be: 90s, 30m, 2h, 7d',
                '30m',
            );
    }

    #[Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $job = $input->getOption('job');
        if ($job !== JobRunner::CATCH_UP && $job !== JobRunner::RECONCILE) {
            $this->error($output, '--job must be catch-up or reconcile.');

            return self::INVALID;
        }

        $config = $this->service(BridgeConfig::class);
        $realm = $input->getOption('realm')
            ?? ($job === JobRunner::CATCH_UP ? $config->catchUpRealm : $config->reconcileRealm);
        $maxAge = $input->getOption('max-age');
        if (!is_string($realm) || $realm === '' || !is_string($maxAge)) {
            $this->error($output, '--realm must be a name.');

            return self::INVALID;
        }

        $runner = $this->service(JobRunner::class);
        try {
            $report = JobReport::for($runner->status($job, $realm), $job, $realm, new DateTimeImmutable(), $maxAge);
        } catch (InvalidArgumentException $exception) {
            $this->error($output, $exception->getMessage());

            return self::INVALID;
        }

        foreach ($report->lines as $line) {
            $output->writeln($line);
        }

        return $report->healthy ? self::SUCCESS : self::FAILURE;
    }
}
