<?php

declare(strict_types=1);

namespace Nowo\AuditKitBundle\Seal\Dbal;

use Nowo\AuditKitBundle\Seal\SealLockedException;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\LockInterface;

use function microtime;
use function usleep;

/**
 * Since 2.3: the one seal lock (one key) shared by the sealer, the checkpoint writer and the redactor. A new lock object
 * per call (nothing kept between units of work).
 *
 * @internal
 *
 * @since 2.3.0
 */
final readonly class SealLock
{
    /** Default lock key prefix (followed by the table prefix) when `sealing.lock_key` is not set. */
    public const RESOURCE = 'nowo_audit_kit.seal.';

    /** Pause between two tries while waiting for the lock (microseconds). */
    public const POLL_MICROSECONDS = 100_000;

    public function __construct(
        private LockFactory $factory,
        private string $key,
        private int $ttl = 300,
        private int $waitSeconds = 30,
    ) {
    }

    /** The lock, acquired without waiting, or null when another holder has it. */
    public function tryAcquire(): ?LockInterface
    {
        $lock = $this->factory->createLock($this->key, $this->ttl);

        return $lock->acquire(false) ? $lock : null;
    }

    /**
     * The lock, waiting up to the configured seconds.
     *
     * @throws SealLockedException when it stays busy
     */
    public function acquire(): LockInterface
    {
        $deadline = microtime(true) + $this->waitSeconds;
        while (true) {
            $lock = $this->tryAcquire();
            if ($lock instanceof LockInterface) {
                return $lock;
            }

            if (microtime(true) >= $deadline) {
                throw new SealLockedException(5);
            }

            usleep(self::POLL_MICROSECONDS);
        }
    }
}
