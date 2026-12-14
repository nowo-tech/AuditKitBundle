<?php

declare(strict_types=1);

namespace Nowo\AuditKitBundle\Settings;

use Nowo\InstanceSettingsBundle\Settings\InstanceSettingsInterface;
use Psr\Log\LoggerInterface;
use Throwable;

use function is_int;
use function max;

/**
 * {@see AuditKitConfigProviderInterface} over the `audit_kit` Instance Settings section
 * ({@see AuditKitRuntimeSettingsSection}); a field left empty falls back to the bundle configuration
 * ({@see ConfiguredAuditKitConfigProvider}). Selected with `runtime_settings.source: instance_settings`.
 *
 * Only the runtime keys of {@see AuditKitSettings::runtimeKeys()} are read: an env-only setting is never taken from
 * the database. Reads the store on every call and keeps nothing, so a saved value applies to the next purge run, in
 * FPM and in worker mode.
 *
 * The retention deletes data, so it fails closed: a stored retention that is not a whole number of days between
 * {@see AuditKitConfig::MIN_PURGE_OLDER_THAN_DAYS} and {@see AuditKitConfig::MAX_PURGE_OLDER_THAN_DAYS}, and a store
 * that cannot be read, give a retention of null (the purge refuses to run) instead of the configured value. The log
 * carries the exception class only, never a stored value.
 *
 * The stored retention is floored at the configured `action_log.purge.older_than_days` (`max(stored, configured)`): an
 * Instance Settings admin can keep rows longer than the operator's policy but never purge them earlier. When the
 * configured retention is null or cannot be read there is no floor to honour and the retention is null (no purge).
 */
final readonly class InstanceSettingsAuditKitConfigProvider implements AuditKitConfigProviderInterface
{
    /**
     * @param InstanceSettingsInterface $settings Instance Settings (the `audit_kit` section)
     * @param AuditKitConfigProviderInterface $fallback bundle configuration ({@see ConfiguredAuditKitConfigProvider})
     * @param LoggerInterface|null $logger warnings without any stored value
     */
    public function __construct(
        private InstanceSettingsInterface $settings,
        private AuditKitConfigProviderInterface $fallback,
        private ?LoggerInterface $logger = null,
    ) {
    }

    /**
     * Stored values over the bundle configuration.
     */
    public function current(): AuditKitConfig
    {
        try {
            $fallback = $this->fallback->current();
        } catch (Throwable $e) {
            // The configured policy is unreadable, so no floor can be applied: fail closed.
            $this->logger?->warning('The configured Audit Kit retention could not be read ({exception_class}); the action log purge will not run.', ['exception_class' => $e::class]);

            return new AuditKitConfig(null, AuditKitConfig::DEFAULT_PURGE_BATCH_SIZE);
        }

        try {
            $days  = $this->settings->get($this->key(AuditKitSettings::PURGE_OLDER_THAN_DAYS));
            $batch = $this->settings->get($this->key(AuditKitSettings::PURGE_BATCH_SIZE));
        } catch (Throwable $e) {
            // Fail closed (data-deleting setting): no retention, so the purge refuses to run.
            $this->logger?->warning('Audit Kit settings could not be read from the instance settings ({exception_class}); the action log purge will not run.', ['exception_class' => $e::class]);

            return new AuditKitConfig(null, $fallback->purgeBatchSize);
        }

        if ($days !== null && (!is_int($days) || $days < AuditKitConfig::MIN_PURGE_OLDER_THAN_DAYS || $days > AuditKitConfig::MAX_PURGE_OLDER_THAN_DAYS)) {
            $this->logger?->warning('The stored audit_kit.purge_older_than_days is not a whole number of days in range; the action log purge will not run.');
            $days = null;
        } elseif ($days === null) {
            $days = $fallback->purgeOlderThanDays;
        } elseif ($fallback->purgeOlderThanDays === null) {
            // No readable configured retention: there is no floor to honour, so the purge refuses to run.
            $days = null;
        } else {
            // A settings admin can lengthen the retention but never shorten it below the operator's configured policy.
            $days = max($days, $fallback->purgeOlderThanDays);
        }

        return new AuditKitConfig($days, is_int($batch) ? $batch : $fallback->purgeBatchSize);
    }

    private function key(string $field): string
    {
        return AuditKitSettings::SECTION . '.' . $field;
    }
}
