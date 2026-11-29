<?php

declare(strict_types=1);

namespace Nowo\AuditKitBundle\Seal;

use LogicException;
use Symfony\Component\Messenger\Exception\UnrecoverableExceptionInterface;

use function interface_exists;

if (interface_exists(UnrecoverableExceptionInterface::class)) {
    /**
     * Since 2.4.0: the hash chain is misconfigured for this environment (e.g. active and unsigned in production, or a
     * `sealing.active` value that is not a boolean). Nothing was written. Fix the configuration; retrying does not
     * help, so Messenger does not retry it (`UnrecoverableExceptionInterface`): a failed message goes to the failure
     * transport at once.
     *
     * @since 2.4.0
     */
    final class SealNotReadyException extends LogicException implements UnrecoverableExceptionInterface
    {
    }
} else {
    // symfony/messenger is optional; the test suite runs with it installed.
    // @codeCoverageIgnoreStart
    /**
     * Since 2.4.0: the same exception without symfony/messenger installed.
     *
     * @since 2.4.0
     */
    final class SealNotReadyException extends LogicException
    {
    }
    // @codeCoverageIgnoreEnd
}
