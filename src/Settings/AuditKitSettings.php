<?php

declare(strict_types=1);

namespace Nowo\AuditKitBundle\Settings;

use function array_filter;
use function array_keys;

/**
 * Declared settings of the bundle (2.5, REQ-RUNTIME-004 rule 5), the same list as the table in
 * docs/CONFIGURATION.md.
 *
 * - `source: port`: runtime settings served by {@see AuditKitConfigProviderInterface}; they may come from the
 *   database (`env_only` false). `key` is the Instance Settings field name (section {@see self::SECTION}).
 * - `source: config`: env-only settings (`env_only` true): compile-time wiring, names of fields or scopes of deletion,
 *   read from the bundle configuration when the container is built and never from the database. `key` is the
 *   configuration path.
 *
 * `config` is the `nowo_audit_kit` configuration path.
 */
final class AuditKitSettings
{
    /** Instance Settings section name of the runtime settings (key prefix `audit_kit.`). */
    public const SECTION = 'audit_kit';

    /** Translation domain of the section labels. */
    public const TRANSLATION_DOMAIN = 'NowoAuditKitBundle';

    public const PURGE_OLDER_THAN_DAYS = 'purge_older_than_days';
    public const PURGE_BATCH_SIZE      = 'purge_batch_size';

    /** {@see self::SETTINGS} `source` of the settings served by {@see AuditKitConfigProviderInterface}. */
    public const SOURCE_PORT = 'port';

    /** {@see self::SETTINGS} `source` of the env-only settings. */
    public const SOURCE_CONFIG = 'config';

    /**
     * The env-style settings of the `nowo_audit_kit` configuration: type, default, secret, env_only, source and
     * configuration path. The bundle owns no secret.
     *
     * @var array<string, array{type: string, default: bool|int|list<string>|string|null, secret: bool, env_only: bool, source: string, config: string}>
     */
    public const SETTINGS = [
        // Runtime settings (REQ-RUNTIME-004): from the bundle configuration or, when the host opts in, the database.
        self::PURGE_OLDER_THAN_DAYS => ['type' => 'int', 'default' => AuditKitConfig::DEFAULT_PURGE_OLDER_THAN_DAYS, 'secret' => false, 'env_only' => false, 'source' => self::SOURCE_PORT, 'config' => 'action_log.purge.older_than_days'],
        self::PURGE_BATCH_SIZE      => ['type' => 'int', 'default' => AuditKitConfig::DEFAULT_PURGE_BATCH_SIZE, 'secret' => false, 'env_only' => false, 'source' => self::SOURCE_PORT, 'config' => 'action_log.purge.batch_size'],

        // Env-only (rule 6): wiring, names of fields, and the scope of what the purge deletes.
        'runtime_settings.source'      => ['type' => 'string', 'default' => 'config', 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'runtime_settings.source'],
        'action_log.scope_context_key' => ['type' => 'string', 'default' => null, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'action_log.scope_context_key'],
        'action_log.purge.actions'     => ['type' => 'list', 'default' => [], 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'action_log.purge.actions'],
    ];

    /**
     * Every declared setting.
     *
     * @return array<string, array{type: string, default: bool|int|list<string>|string|null, secret: bool, env_only: bool, source: string, config: string}>
     */
    public static function settings(): array
    {
        return self::SETTINGS;
    }

    /**
     * Keys (Instance Settings field names) of the settings the port serves.
     *
     * @return list<string>
     */
    public static function runtimeKeys(): array
    {
        return array_keys(array_filter(self::SETTINGS, static fn (array $setting): bool => $setting['source'] === self::SOURCE_PORT));
    }
}
