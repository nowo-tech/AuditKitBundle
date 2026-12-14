<?php

declare(strict_types=1);

namespace Nowo\AuditKitBundle\Settings;

/**
 * {@see AuditKitConfigProviderInterface} that reads only the bundle configuration (and the `%env()%` values in it):
 * the 2.4 behaviour, and the default unless the host opts in to `runtime_settings.source: instance_settings` or
 * aliases the port to its own provider.
 *
 * The values are fixed for the process (they come from env and YAML), so the provider builds its settings once.
 * Immutable and stateless: worker-safe.
 */
final readonly class ConfiguredAuditKitConfigProvider implements AuditKitConfigProviderInterface
{
    private AuditKitConfig $config;

    /**
     * @param int $purgeOlderThanDays `action_log.purge.older_than_days`
     * @param int $purgeBatchSize `action_log.purge.batch_size`
     */
    public function __construct(
        int $purgeOlderThanDays = AuditKitConfig::DEFAULT_PURGE_OLDER_THAN_DAYS,
        int $purgeBatchSize = AuditKitConfig::DEFAULT_PURGE_BATCH_SIZE,
    ) {
        $this->config = new AuditKitConfig($purgeOlderThanDays, $purgeBatchSize);
    }

    /**
     * The configured settings.
     */
    public function current(): AuditKitConfig
    {
        return $this->config;
    }
}
