<?php

declare(strict_types=1);

namespace Nowo\AuditKitBundle\Tests\Integration\Seal;

use Throwable;

use function str_contains;

/**
 * Faults armed by a test (a public service shared by every {@see FailingSealWrites} copy) on the sealer's INSERT:
 * {@see self::$failure} is thrown once, or with {@see self::$duplicate} another sealer's row is written at the same
 * chain position first (as a concurrent sealer without a shared lock would commit), so the database itself raises the
 * unique violation. {@see self::$skip} inserts pass untouched first.
 */
final class SealFaults
{
    public const CONCURRENT_ROW = "INSERT INTO nowo_audit_seal (chain_seq, action_log_id, prev_hash, row_hash, algo, sealed_at) SELECT COALESCE(MAX(chain_seq), 0) + 1, -1, 'x', 'x', 'v1', '2026-01-01 00:00:00' FROM nowo_audit_seal";

    private const SEALER_INSERT = 'INSERT INTO nowo_audit_seal (chain_seq, kind, action_log_id, prev_hash, row_hash, row_salt';

    public ?Throwable $failure = null;

    public bool $duplicate = false;

    public int $skip = 0;

    /** Throws the armed failure, or returns true when a concurrent row must be written first. */
    public function disturb(string $sql): bool
    {
        if ((!$this->failure instanceof Throwable && !$this->duplicate) || !str_contains($sql, self::SEALER_INSERT)) {
            return false;
        }

        if ($this->skip > 0) {
            --$this->skip;

            return false;
        }

        if ($this->failure instanceof Throwable) {
            $failure       = $this->failure;
            $this->failure = null;

            throw $failure;
        }

        $this->duplicate = false;

        return true;
    }
}
