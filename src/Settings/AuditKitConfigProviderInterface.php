<?php

declare(strict_types=1);

namespace Nowo\AuditKitBundle\Settings;

/**
 * Source of the env-style runtime settings of the bundle (2.5, REQ-RUNTIME-004): the retention and the batch size of
 * `nowo:audit-kit:action-log:purge`. The full list, env-only settings included, is {@see AuditKitSettings::SETTINGS}.
 *
 * The purge command asks the port on every run, never once when the container is built, so a value changed in the
 * database applies to the next run without a cache clear or a worker restart. The returned {@see AuditKitConfig}
 * validates every value itself: an implementation is never trusted, and an invalid retention makes the purge refuse
 * to run (it deletes data, so it fails closed).
 *
 * Default implementations: {@see ConfiguredAuditKitConfigProvider} (bundle configuration and env, the 2.4 behaviour)
 * and, when the host sets `runtime_settings.source: instance_settings`, {@see InstanceSettingsAuditKitConfigProvider}
 * (the `audit_kit` Instance Settings section over the bundle configuration). A host serves the settings from its own
 * store by aliasing this interface to its service. An implementation must be worker-safe: do not memoize across
 * requests, or reset the memo with `kernel.reset`.
 */
interface AuditKitConfigProviderInterface
{
    /**
     * Effective settings for a run happening now.
     */
    public function current(): AuditKitConfig;
}
