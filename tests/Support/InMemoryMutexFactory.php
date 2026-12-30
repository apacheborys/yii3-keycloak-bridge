<?php

declare(strict_types=1);

namespace Apacheborys\Yii3KeycloakBridge\Tests\Support;

use Override;
use Yiisoft\Mutex\MutexFactoryInterface;
use Yiisoft\Mutex\MutexInterface;

/**
 * Mutexes held in memory, as if by separate processes: yiisoft/mutex's own drivers treat two mutexes of one process
 * as one holder.
 */
final class InMemoryMutexFactory implements MutexFactoryInterface
{
    /** @var array<string, true> */
    public array $held = [];

    /** @var list<string> */
    public array $created = [];

    #[Override]
    public function create(string $name): MutexInterface
    {
        $this->created[] = $name;

        return new class ($this, $name) implements MutexInterface {
            private bool $mine = false;

            public function __construct(
                private readonly InMemoryMutexFactory $factory,
                private readonly string $name,
            ) {}

            #[Override]
            public function acquire(int $timeout = 0): bool
            {
                if (isset($this->factory->held[$this->name])) {
                    return false;
                }

                $this->factory->held[$this->name] = true;

                return $this->mine = true;
            }

            #[Override]
            public function release(): void
            {
                if ($this->mine) {
                    unset($this->factory->held[$this->name]);
                    $this->mine = false;
                }
            }
        };
    }

    #[Override]
    public function createAndAcquire(string $name, int $timeout = 0): MutexInterface
    {
        $mutex = $this->create($name);
        $mutex->acquire($timeout);

        return $mutex;
    }
}
