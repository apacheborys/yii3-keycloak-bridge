<?php

declare(strict_types=1);

namespace Apacheborys\Yii3KeycloakBridge\Console;

use Apacheborys\Yii3KeycloakBridge\Di\ServicesFactory;
use Apacheborys\Yii3KeycloakBridge\Settings;
use LogicException;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\ContainerInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * The bridge's commands take the container, not their services: `./yii list` builds every command, and an app
 * whose Keycloak params are not set yet must still list them. A service is built when a command runs, and a wrong
 * configuration fails there with the core's message. The output is the Laravel bridge's (TDD-006 §4.4.4).
 *
 * @internal
 */
abstract class KeycloakCommand extends Command
{
    public function __construct(protected readonly ContainerInterface $container)
    {
        parent::__construct();
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $id
     *
     * @return T
     */
    protected function service(string $id): object
    {
        $service = $this->container->get($id);
        if (!$service instanceof $id) {
            throw new LogicException(sprintf('The container gives a %s for %s.', get_debug_type($service), $id));
        }

        return $service;
    }

    /**
     * True when the cache under the `cache` param keeps nothing between processes.
     */
    protected function cacheIsInMemory(): bool
    {
        return ServicesFactory::isInMemory(
            ServicesFactory::cache($this->container, $this->service(Settings::class)->cache),
        );
    }

    protected function error(OutputInterface $output, string $message): void
    {
        $output->writeln('<error>ERROR</error>  ' . $message);
    }

    /**
     * @return list<string> the non-blank values of a repeatable option, trimmed, without a leading backslash
     */
    protected static function names(InputInterface $input, string $option): array
    {
        $names = [];
        $given = $input->getOption($option);
        foreach (is_array($given) ? $given : [] as $value) {
            $name = is_string($value) ? ltrim(trim($value), '\\') : '';
            if ($name !== '' && !in_array($name, $names, true)) {
                $names[] = $name;
            }
        }

        return $names;
    }

    /**
     * The message of the first exception a container wrapped, so the core's or the client's message is shown.
     */
    protected static function reason(\Throwable $exception): string
    {
        while ($exception instanceof ContainerExceptionInterface && $exception->getPrevious() !== null) {
            $exception = $exception->getPrevious();
        }

        return $exception->getMessage();
    }
}
