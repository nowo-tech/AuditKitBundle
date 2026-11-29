<?php

declare(strict_types=1);

namespace Nowo\AuditKitBundle\Seal;

use function filter_var;
use function get_debug_type;
use function is_bool;
use function is_int;
use function is_string;
use function sprintf;

use const FILTER_NULL_ON_FAILURE;
use const FILTER_VALIDATE_BOOL;

/**
 * Since 2.4.0: runtime state of the hash chain while `sealing.enabled` (compile time) is on.
 *
 * `sealing.active` may be an env placeholder (`%env(bool:AUDIT_SEAL_ACTIVE)%`): the container resolves it when it
 * builds this service, and {@see self::active()} normalises the value on every call (no static state, nothing cached
 * here). {@see self::assertSigned()} is the production guard: unsigned chain entries are refused when the kernel is
 * not in debug mode, unless `signing.allow_unsigned` is true. While the chain is inactive the DBAL redactor and
 * checkpoint writer call it only when they would write a chain entry or delete a sealed row (an empty chain never throws).
 *
 * @since 2.4.0
 */
final readonly class SealActivation
{
    public const UNSIGNED_IN_PRODUCTION = 'Audit sealing is active with "nowo_audit_kit.sealing.signing.algorithm: none" while kernel.debug is false: '
        . 'checkpoint and redaction entries and head anchors would be unsigned, so anyone with write access to the database could forge them. '
        . 'Configure "sealing.signing.algorithm" (hmac-sha256 or ed25519) with "sealing.signing.key", or "sealing.signing.service"; '
        . 'or accept the risk with "sealing.signing.allow_unsigned: true" (warning only). '
        . 'Switching the chain off with "sealing.active: false" does not lift this guard for erasure and deletes that could remove a sealed row.';

    /**
     * @param bool|int|string|null $active resolved value of `sealing.active` (a bool, or an env value such as "0" / "true")
     * @param bool $signed whether a signing key provider is configured
     * @param bool $debug kernel.debug
     * @param bool $allowUnsigned `sealing.signing.allow_unsigned`
     */
    public function __construct(
        private bool|int|string|null $active = true,
        private bool $signed = false,
        private bool $debug = false,
        private bool $allowUnsigned = false,
    ) {
    }

    /** Whether the chain is switched on now. */
    public function active(): bool
    {
        if (is_bool($this->active)) {
            return $this->active;
        }

        $value = is_int($this->active) || is_string($this->active)
            ? filter_var((string) $this->active, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE)
            : null;
        if ($value === null) {
            throw new SealNotReadyException(sprintf('"nowo_audit_kit.sealing.active" must resolve to a boolean, got %s. Use "%%env(bool:AUDIT_SEAL_ACTIVE)%%".', is_string($this->active) ? '"' . $this->active . '"' : get_debug_type($this->active)));
        }

        return $value;
    }

    /**
     * Throws {@see SealNotReadyException} when chain entries would be written or verified unsigned in production.
     *
     * @throws SealNotReadyException
     */
    public function assertSigned(): void
    {
        if (!$this->signed && !$this->debug && !$this->allowUnsigned) {
            throw new SealNotReadyException(self::UNSIGNED_IN_PRODUCTION);
        }
    }
}
