<?php

declare(strict_types=1);

namespace Apacheborys\Yii3KeycloakBridge\Console;

use Apacheborys\KeycloakBridgeCore\Config\BridgeConfig;
use Apacheborys\KeycloakBridgeCore\Events\EventsReconciler;
use Apacheborys\KeycloakBridgeCore\Events\JobRunner;
use DateTimeImmutable;
use Exception;
use Override;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Dispatches KeycloakUserReconciled for every Keycloak user of the realm, and KeycloakUserMissing for every local
 * user Keycloak no longer has (from the app's LocalUserIteratorInterface, when bound), as
 * `keycloak:events:reconcile` of the other apps.
 */
#[AsCommand(
    name: 'keycloak:events:reconcile',
    description: 'Dispatch an event for every Keycloak user and for every local user missing there.',
)]
final class EventsReconcileCommand extends KeycloakCommand
{
    #[Override]
    protected function configure(): void
    {
        $this
            ->addOption(
                'realm',
                null,
                InputOption::VALUE_REQUIRED,
                'The realm to reconcile. Default: events.reconcile.realm, else client_realm',
            )
            ->addOption(
                'since',
                null,
                InputOption::VALUE_REQUIRED,
                'Only users created at or after this date (missing users are still reported)',
            );
    }

    #[Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $realm = $input->getOption('realm') ?? $this->service(BridgeConfig::class)->reconcileRealm;
        if (!is_string($realm) || $realm === '') {
            $this->error($output, '--realm must be a name.');

            return self::INVALID;
        }

        $since = null;
        $sinceOption = $input->getOption('since');
        if (is_string($sinceOption) && $sinceOption !== '') {
            try {
                $since = new DateTimeImmutable($sinceOption);
            } catch (Exception) {
                $this->error($output, sprintf('--since: "%s" is not a date.', $sinceOption));

                return self::FAILURE;
            }
        }

        $reconciler = $this->service(EventsReconciler::class);
        $runner = $this->service(JobRunner::class);
        if (!$runner->hasLock()) {
            $output->writeln('<comment>WARNING</comment> ' . sprintf(JobRunner::NO_LOCK_WARNING, JobRunner::RECONCILE));
        }

        $job = static function () use ($reconciler, $output, $realm, $since): array {
            $result = $reconciler->run($realm, $since);
            $output->writeln(sprintf(
                'Realm %s: %d users reconciled, %d local users missing in Keycloak%s.',
                $realm,
                $result->getReconciled(),
                $result->getMissing(),
                $result->areLocalUsersChecked() ? '' : ' (no LocalUserIteratorInterface bound)',
            ));

            return $result->toCounts();
        };
        if (!$runner->run(JobRunner::RECONCILE, $realm, $job)->ran) {
            $output->writeln(sprintf(JobRunner::BUSY_MESSAGE, $realm));
        }

        return self::SUCCESS;
    }
}
