<?php

declare(strict_types=1);

namespace Apacheborys\Yii3KeycloakBridge\Console;

use Apacheborys\KeycloakBridgeCore\Config\BridgeConfig;
use Apacheborys\KeycloakBridgeCore\Events\EventsCatchUp;
use Apacheborys\KeycloakPhpClient\Event\EventFeedCursor;
use Apacheborys\KeycloakPhpClient\Event\EventFeedUnsupportedException;
use DateTimeImmutable;
use Exception;
use Override;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Reads the realm's stored events from the cursor on and dispatches them, as `keycloak:events:catch-up` of the
 * other apps. Needs events.catch_up.enabled.
 */
#[AsCommand(name: 'keycloak:events:catch-up', description: 'Dispatch the Keycloak events stored since the last run.')]
final class EventsCatchUpCommand extends KeycloakCommand
{
    #[Override]
    protected function configure(): void
    {
        $this
            ->addOption(
                'realm',
                null,
                InputOption::VALUE_REQUIRED,
                'The realm to read. Default: events.catch_up.realm, else client_realm',
            )
            ->addOption(
                'since',
                null,
                InputOption::VALUE_REQUIRED,
                'Where to start when no cursor is stored, for example "now" or "2026-12-20T00:00:00Z"',
            )
            ->addOption(
                'from-start',
                null,
                InputOption::VALUE_NONE,
                'Start from the oldest stored event when no cursor is stored',
            )
            ->addOption('max-pages', null, InputOption::VALUE_REQUIRED, 'Stop after this many reads (0: all)', '0');
    }

    #[Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $config = $this->service(BridgeConfig::class);
        if (!$config->catchUpEnabled) {
            $this->error($output, sprintf(
                '%s.events.catch_up.enabled is false: enable it, with a client that may read events, to catch up.',
                $config->prefix,
            ));

            return self::FAILURE;
        }

        $realm = $input->getOption('realm') ?? $config->catchUpRealm;
        $maxPages = $input->getOption('max-pages');
        if (!is_string($realm) || $realm === '' || !is_string($maxPages) || preg_match('/^\d+$/D', $maxPages) !== 1) {
            $this->error($output, '--realm must be a name and --max-pages a whole number.');

            return self::INVALID;
        }

        $catchUp = $this->service(EventsCatchUp::class);
        $cursor = $catchUp->storedCursor($realm) ?? $this->startingPoint($input, $output, $realm);
        if ($cursor === null) {
            return self::FAILURE;
        }

        try {
            $result = $catchUp->run($realm, $cursor, (int) $maxPages);
        } catch (EventFeedUnsupportedException $exception) {
            $this->error($output, $exception->getMessage() . ' Run keycloak:events:reconcile instead.');

            return self::FAILURE;
        }

        $output->writeln(sprintf(
            'Realm %s: %d dispatched, %d duplicates, cursor at %s.',
            $realm,
            $result->getDispatched(),
            $result->getDuplicates(),
            new DateTimeImmutable('@' . intdiv($result->getCursor()->getTimeMs(), 1000))->format(DATE_ATOM),
        ));

        return self::SUCCESS;
    }

    private function startingPoint(InputInterface $input, OutputInterface $output, string $realm): ?EventFeedCursor
    {
        if ($input->getOption('from-start') === true) {
            return EventFeedCursor::fromTheStart();
        }

        $since = $input->getOption('since');
        if (!is_string($since) || $since === '') {
            $this->error($output, sprintf(
                'No cursor is stored for realm %s. Run once with --since=now (or a date) or --from-start. '
                . 'If a cursor was stored before, its store was emptied: run keycloak:events:reconcile too.',
                $realm,
            ));

            return null;
        }

        try {
            return EventFeedCursor::since(new DateTimeImmutable($since));
        } catch (Exception) {
            $this->error($output, sprintf('--since: "%s" is not a date.', $since));

            return null;
        }
    }
}
