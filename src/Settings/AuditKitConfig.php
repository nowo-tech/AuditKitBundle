<?php

declare(strict_types=1);

namespace Nowo\AuditKitBundle\Settings;

use function is_int;
use function max;
use function min;

/**
 * Effective runtime settings of the bundle (REQ-RUNTIME-004). Immutable; validates every value it gets.
 *
 * `purgeOlderThanDays` is null when the value is not a whole number of at least one day: the purge deletes data, so
 * a missing or invalid retention never falls back to a default (the command refuses to run). `purgeBatchSize` is
 * clamped to {@see self::MIN_PURGE_BATCH_SIZE}..{@see self::MAX_PURGE_BATCH_SIZE}.
 */
final readonly class AuditKitConfig
{
    public const DEFAULT_PURGE_OLDER_THAN_DAYS = 90;
    public const DEFAULT_PURGE_BATCH_SIZE      = 1000;

    public const MIN_PURGE_OLDER_THAN_DAYS = 1;
    /** Upper bound of a value that comes from the database (a configured value only has to be at least 1). */
    public const MAX_PURGE_OLDER_THAN_DAYS = 36500;
    public const MIN_PURGE_BATCH_SIZE      = 1;
    public const MAX_PURGE_BATCH_SIZE      = 100000;

    /** Retention in days, or null when it is invalid (the purge refuses to run). */
    public ?int $purgeOlderThanDays;

    public int $purgeBatchSize;

    public function __construct(
        mixed $purgeOlderThanDays = self::DEFAULT_PURGE_OLDER_THAN_DAYS,
        mixed $purgeBatchSize = self::DEFAULT_PURGE_BATCH_SIZE,
    ) {
        $this->purgeOlderThanDays = is_int($purgeOlderThanDays) && $purgeOlderThanDays >= self::MIN_PURGE_OLDER_THAN_DAYS ? $purgeOlderThanDays : null;
        $this->purgeBatchSize     = is_int($purgeBatchSize) ? max(self::MIN_PURGE_BATCH_SIZE, min(self::MAX_PURGE_BATCH_SIZE, $purgeBatchSize)) : self::DEFAULT_PURGE_BATCH_SIZE;
    }
}
