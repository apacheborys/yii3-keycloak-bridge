<?php

declare(strict_types=1);

namespace Apacheborys\Yii3KeycloakBridge\Console;

use Apacheborys\KeycloakBridgeCore\SigningKeys\SigningKeyRefresher;
use Override;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Fetches the signing keys of the allowed issuers' realms into the shared cache, for a scheduler: the web
 * processes then find them there. As `keycloak:signing-keys:refresh` of the other apps.
 */
#[AsCommand(
    name: 'keycloak:signing-keys:refresh',
    description: "Fetch the Keycloak signing keys of the allowed issuers' realms into the cache.",
)]
final class RefreshSigningKeysCommand extends KeycloakCommand
{
    #[Override]
    protected function configure(): void
    {
        $this->addOption(
            'realm',
            null,
            InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY,
            'Realm to refresh (repeatable). Default: the realms of security.allowed_issuers',
        );
    }

    #[Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $refresher = $this->service(SigningKeyRefresher::class);
        if ($this->cacheIsInMemory()) {
            $output->writeln(
                '<comment>WARNING</comment> the cache keeps nothing between processes: this refresh does not reach '
                . 'the web processes. Bind a shared PSR-16 cache (Redis, Memcached, files).',
            );
        }

        $requested = self::names($input, 'realm');
        $realms = $requested !== [] ? $requested : $refresher->realms();
        if ($realms === []) {
            $this->error(
                $output,
                'No realm to refresh: security.allowed_issuers contains no ".../realms/{name}" issuer.',
            );

            return self::FAILURE;
        }

        $failed = false;
        foreach ($refresher->refresh($realms) as $realm => $failure) {
            if ($failure === null) {
                $output->writeln(sprintf('<info>OK</info>     %s', $realm));
                continue;
            }

            $failed = true;
            $output->writeln(sprintf('<error>FAILED</error> %s: %s', $realm, $failure->getMessage()));
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
