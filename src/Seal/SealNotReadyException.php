<?php

declare(strict_types=1);

namespace Nowo\AuditKitBundle\Seal;

use LogicException;

/**
 * Since 2.3.1: the hash chain is misconfigured for this environment (e.g. active and unsigned in production, or a
 * `sealing.active` value that is not a boolean). Nothing was written. Fix the configuration; retrying does not help.
 *
 * @since 2.3.1
 */
final class SealNotReadyException extends LogicException
{
}
