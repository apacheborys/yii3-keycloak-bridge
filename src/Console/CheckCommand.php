<?php

declare(strict_types=1);

namespace Apacheborys\Yii3KeycloakBridge\Console;

use Apacheborys\KeycloakBridgeCore\Assembly\BridgeServices;
use Apacheborys\KeycloakBridgeCore\Config\UserEntityConfig;
use Apacheborys\KeycloakBridgeCore\Events\JobRunner;
use Apacheborys\KeycloakPhpClient\DTO\Request\Oidc\OidcTokenRequestDto;
use Apacheborys\KeycloakPhpClient\Entity\KeycloakUserInterface;
use Apacheborys\Yii3KeycloakBridge\Export\ExportableUserSourceInterface;
use Override;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;
use Yiisoft\Mutex\MutexFactoryInterface;

/**
 * Finds configuration errors before the first request does, for deployments (TDD-006 §4.4.4):
 *
 * - builds the configuration and every user entity configuration;
 * - reads each mapped property of one pending user of each class, from the app's ExportableUserSourceInterface;
 * - gets a client-credentials token, which checks the base URL, the realm, the client id and the secret;
 * - warns when the cache keeps nothing between processes.
 *
 * Exit 1 on any failure; a warning alone exits 0.
 */
#[AsCommand(
    name: 'keycloak:check',
    description: 'Check the Keycloak configuration, mapped user properties and client credentials.',
)]
final class CheckCommand extends KeycloakCommand
{
    #[Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $services = $this->service(BridgeServices::class);
            $entities = $services->userEntities();
        } catch (Throwable $exception) {
            $output->writeln(sprintf('<error>FAILED</error> configuration: %s', self::reason($exception)));

            return self::FAILURE;
        }

        $output->writeln('<info>OK</info>     configuration');
        $source = $this->container->has(ExportableUserSourceInterface::class)
            ? $this->service(ExportableUserSourceInterface::class)
            : null;
        $failed = false;
        foreach ($entities as $entity) {
            $failed = !$this->checkUserClass($entity, $source, $output) || $failed;
        }

        $failed = !$this->checkCredentials($services, $output) || $failed;

        if ($this->cacheIsInMemory()) {
            $output->writeln(
                '<comment>WARNING</comment> the cache keeps nothing between processes: signing keys are fetched '
                . 'again on every request and events are not deduplicated. Bind a shared PSR-16 cache.',
            );
        }

        if (!$this->service(JobRunner::class)->hasLock()) {
            $output->writeln('<comment>WARNING</comment> no ' . MutexFactoryInterface::class . ' is bound: ' . sprintf(
                JobRunner::NO_LOCK_WARNING,
                'keycloak:events:catch-up and keycloak:events:reconcile',
            ));
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    private function checkUserClass(
        UserEntityConfig $entity,
        ?ExportableUserSourceInterface $source,
        OutputInterface $output,
    ): bool {
        /** @var class-string $class */
        $class = $entity->getClassName();
        if ($source === null) {
            $output->writeln(sprintf('<comment>SKIPPED</comment> %s: no ExportableUserSourceInterface bound', $class));

            return true;
        }

        try {
            $user = self::first($source->pending($class));
            if ($user === null) {
                $output->writeln(sprintf(
                    '<comment>SKIPPED</comment> %s: no pending user to read the mapped properties from',
                    $class,
                ));

                return true;
            }

            foreach ($entity->getAttributeConfigs() as $attribute) {
                $attribute->resolveValue($user);
            }
        } catch (Throwable $exception) {
            $output->writeln(sprintf('<error>FAILED</error> %s: %s', $class, $exception->getMessage()));

            return false;
        }

        $output->writeln(sprintf('<info>OK</info>     %s', $class));

        return true;
    }

    /**
     * @param iterable<KeycloakUserInterface> $users
     */
    private static function first(iterable $users): ?KeycloakUserInterface
    {
        foreach ($users as $user) {
            return $user;
        }

        return null;
    }

    private function checkCredentials(BridgeServices $services, OutputInterface $output): bool
    {
        $config = $services->config();

        try {
            $services->keycloakHttpClient()->requestOidcToken(OidcTokenRequestDto::forClientCredentials(
                $config->clientRealm,
                $config->clientId,
                $config->clientSecret,
            ));
        } catch (Throwable $exception) {
            $output->writeln(sprintf('<error>FAILED</error> client credentials: %s', $exception->getMessage()));

            return false;
        }

        $output->writeln(sprintf(
            '<info>OK</info>     client credentials (%s in realm %s)',
            $config->clientId,
            $config->clientRealm,
        ));

        return true;
    }
}
