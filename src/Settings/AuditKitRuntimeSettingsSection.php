<?php

declare(strict_types=1);

namespace Nowo\AuditKitBundle\Settings;

use Nowo\InstanceSettingsBundle\Section\AbstractSettingsSection;
use Nowo\InstanceSettingsBundle\Section\SettingField;
use Symfony\Component\Validator\Constraints\Range;

/**
 * The `audit_kit` Instance Settings section (2.5, REQ-RUNTIME-004): the runtime settings of {@see AuditKitSettings}
 * that may come from the database. Registered only with `runtime_settings.source: instance_settings`. A field left
 * empty falls back to the bundle configuration ({@see InstanceSettingsAuditKitConfigProvider}); a retention outside
 * the range makes the purge refuse to run. The ranges match the validation of {@see AuditKitConfig}.
 */
final class AuditKitRuntimeSettingsSection extends AbstractSettingsSection
{
    /**
     * `audit_kit`.
     */
    public function getName(): string
    {
        return AuditKitSettings::SECTION;
    }

    /**
     * Title key.
     */
    public function getLabel(): string
    {
        return 'settings.audit_kit.label';
    }

    /**
     * `NowoAuditKitBundle`.
     */
    public function getTranslationDomain(): string
    {
        return AuditKitSettings::TRANSLATION_DOMAIN;
    }

    /**
     * Intro key.
     */
    public function getIntro(): string
    {
        return 'settings.audit_kit.intro';
    }

    /**
     * UiKit icon.
     */
    public function getIcon(): string
    {
        return 'tabler:history';
    }

    /**
     * Fields in form order.
     *
     * @return iterable<SettingField>
     */
    public function getFields(): iterable
    {
        yield SettingField::int(AuditKitSettings::PURGE_OLDER_THAN_DAYS, null, 'settings.audit_kit.purge_older_than_days', 'settings.audit_kit.purge_older_than_days_help', constraints: [new Range(min: AuditKitConfig::MIN_PURGE_OLDER_THAN_DAYS, max: AuditKitConfig::MAX_PURGE_OLDER_THAN_DAYS)]);
        yield SettingField::int(AuditKitSettings::PURGE_BATCH_SIZE, null, 'settings.audit_kit.purge_batch_size', constraints: [new Range(min: AuditKitConfig::MIN_PURGE_BATCH_SIZE, max: AuditKitConfig::MAX_PURGE_BATCH_SIZE)]);
    }
}
