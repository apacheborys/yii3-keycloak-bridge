<?php

declare(strict_types=1);

namespace Apacheborys\Yii3KeycloakBridge\Events;

use Apacheborys\KeycloakBridgeCore\Events\JobLeaseInterface;
use Apacheborys\KeycloakBridgeCore\Events\JobLockInterface;
use Override;
use Yiisoft\Mutex\MutexFactoryInterface;
use Yiisoft\Mutex\MutexInterface;

/**
 * The core's job lock on the app's yiisoft/mutex (keycloak-cluster TDD-007 §4.1). The mutex driver decides how a
 * crashed run's lock goes: a file mutex goes with the process, a Redis mutex after the TTL of its factory. So the
 * core's TTL is not passed on.
 */
final readonly class YiiMutexJobLock implements JobLockInterface
{
    public function __construct(private MutexFactoryInterface $mutexes) {}

    #[Override]
    public function acquire(string $name, int $ttlSeconds): ?JobLeaseInterface
    {
        $mutex = $this->mutexes->create($name);

        return $mutex->acquire() ? new readonly class ($mutex) implements JobLeaseInterface {
            public function __construct(private MutexInterface $mutex) {}

            #[Override]
            public function release(): void
            {
                $this->mutex->release();
            }
        } : null;
    }
}
