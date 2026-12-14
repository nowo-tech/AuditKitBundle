<?php

declare(strict_types=1);

namespace Nowo\AuditKitBundle\Tests\Unit\Settings;

use Nowo\AuditKitBundle\DependencyInjection\Configuration;
use Nowo\AuditKitBundle\DependencyInjection\NowoAuditKitExtension;
use Nowo\AuditKitBundle\Settings\AuditKitConfig;
use Nowo\AuditKitBundle\Settings\AuditKitConfigProviderInterface;
use Nowo\AuditKitBundle\Settings\AuditKitRuntimeSettingsSection;
use Nowo\AuditKitBundle\Settings\AuditKitSettings;
use Nowo\AuditKitBundle\Settings\ConfiguredAuditKitConfigProvider;
use Nowo\AuditKitBundle\Settings\InstanceSettingsAuditKitConfigProvider;
use Nowo\AuditKitBundle\Tests\Support\RecordingInstanceSettings;
use Nowo\AuditKitBundle\Tests\Support\RecordingLogger;
use Nowo\InstanceSettingsBundle\Section\SettingField;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\DependencyInjection\ContainerBuilder;

use function array_map;
use function explode;
use function iterator_to_array;
use function json_encode;
use function sort;

use const JSON_THROW_ON_ERROR;

/** REQ-RUNTIME-004 (2.5): the settings port, its value object, the declared settings and the Instance Settings provider and section. */
final class RuntimeSettingsTest extends TestCase
{
    public function testDefaultsMatchTheConfigurationDefaults(): void
    {
        $config = new AuditKitConfig();
        self::assertSame(90, $config->purgeOlderThanDays);
        self::assertSame(1000, $config->purgeBatchSize);

        $processed = (new Processor())->processConfiguration(new Configuration(), []);
        foreach (AuditKitSettings::SETTINGS as $setting) {
            $value = $processed;
            foreach (explode('.', $setting['config']) as $part) {
                $value = $value[$part];
            }
            self::assertSame($setting['default'], $value, $setting['config']);
        }
        self::assertSame('config', $processed['runtime_settings']['source']);
    }

    public function testRetentionFailsClosedAndBatchSizeIsClamped(): void
    {
        self::assertNull((new AuditKitConfig(0))->purgeOlderThanDays);
        self::assertNull((new AuditKitConfig(-5))->purgeOlderThanDays);
        self::assertNull((new AuditKitConfig('30'))->purgeOlderThanDays, 'not a whole number');
        self::assertNull((new AuditKitConfig(null))->purgeOlderThanDays, 'no default for a data-deleting value');
        self::assertSame(1, (new AuditKitConfig(1))->purgeOlderThanDays);
        self::assertSame(50_000, (new AuditKitConfig(50_000))->purgeOlderThanDays, 'a configured value has no upper bound');

        self::assertSame(1, (new AuditKitConfig(30, -4))->purgeBatchSize);
        self::assertSame(1, (new AuditKitConfig(30, 0))->purgeBatchSize);
        self::assertSame(100_000, (new AuditKitConfig(30, 9_999_999))->purgeBatchSize);
        self::assertSame(1000, (new AuditKitConfig(30, 'x'))->purgeBatchSize);
    }

    public function testConfiguredProviderServesTheConfiguration(): void
    {
        $provider = new ConfiguredAuditKitConfigProvider(30, 250);
        self::assertSame(30, $provider->current()->purgeOlderThanDays);
        self::assertSame(250, $provider->current()->purgeBatchSize);
        self::assertSame(90, (new ConfiguredAuditKitConfigProvider())->current()->purgeOlderThanDays);
    }

    public function testInstanceSettingsProviderOverlaysStoredValues(): void
    {
        $settings = new RecordingInstanceSettings();
        $provider = new InstanceSettingsAuditKitConfigProvider($settings, new ConfiguredAuditKitConfigProvider(30, 250));

        // Nothing stored: the configuration applies.
        self::assertSame(30, $provider->current()->purgeOlderThanDays);
        self::assertSame(250, $provider->current()->purgeBatchSize);

        // A value saved later applies to the next call, with no rebuild (worker mode).
        $settings->values = ['audit_kit.purge_older_than_days' => 45, 'audit_kit.purge_batch_size' => 10];
        self::assertSame(45, $provider->current()->purgeOlderThanDays);
        self::assertSame(10, $provider->current()->purgeBatchSize);

        // A stored value shorter than the configured retention is floored at the configured one.
        $settings->values = ['audit_kit.purge_older_than_days' => 7];
        self::assertSame(30, $provider->current()->purgeOlderThanDays);
        self::assertSame(250, $provider->current()->purgeBatchSize);

        // A longer stored value wins; an equal one is kept.
        $settings->values = ['audit_kit.purge_older_than_days' => 400];
        self::assertSame(400, $provider->current()->purgeOlderThanDays);
        $settings->values = ['audit_kit.purge_older_than_days' => 30];
        self::assertSame(30, $provider->current()->purgeOlderThanDays);
    }

    public function testAnUnreadableConfiguredRetentionKeepsNullSoThePurgeRefuses(): void
    {
        $logger   = new RecordingLogger();
        $settings = new RecordingInstanceSettings(['audit_kit.purge_older_than_days' => 45]);

        // Configured retention null: no floor to honour.
        $nullConfigured = new class implements AuditKitConfigProviderInterface {
            public function current(): AuditKitConfig
            {
                return new AuditKitConfig(null, 100);
            }
        };
        self::assertNull((new InstanceSettingsAuditKitConfigProvider($settings, $nullConfigured, $logger))->current()->purgeOlderThanDays);

        // Configured provider throws.
        $throwing = new class implements AuditKitConfigProviderInterface {
            public function current(): AuditKitConfig
            {
                throw new RuntimeException('boom');
            }
        };
        self::assertNull((new InstanceSettingsAuditKitConfigProvider($settings, $throwing, $logger))->current()->purgeOlderThanDays);
        self::assertCount(1, $logger->records);
        self::assertStringNotContainsString('boom', json_encode($logger->records, JSON_THROW_ON_ERROR));
    }

    public function testOnlyRuntimeKeysAreRead(): void
    {
        $settings = new RecordingInstanceSettings(['audit_kit.purge_actions' => 'all', 'audit_kit.scope_context_key' => 'x']);
        (new InstanceSettingsAuditKitConfigProvider($settings, new ConfiguredAuditKitConfigProvider()))->current();

        $read = $settings->keys;
        sort($read);
        self::assertSame(['audit_kit.purge_batch_size', 'audit_kit.purge_older_than_days'], $read);
        self::assertSame([], $settings->secretKeys);
    }

    public function testAnInvalidStoredRetentionFailsClosedWithoutQuotingTheValue(): void
    {
        $logger = new RecordingLogger();
        foreach ([0, -1, 36_501, 'ninety', true, 12.5] as $bad) {
            $settings = new RecordingInstanceSettings(['audit_kit.purge_older_than_days' => $bad, 'audit_kit.purge_batch_size' => 20]);
            $config   = (new InstanceSettingsAuditKitConfigProvider($settings, new ConfiguredAuditKitConfigProvider(30), $logger))->current();
            self::assertNull($config->purgeOlderThanDays, json_encode($bad, JSON_THROW_ON_ERROR));
            self::assertSame(20, $config->purgeBatchSize);
        }
        self::assertCount(6, $logger->records);
        self::assertStringNotContainsString('ninety', json_encode($logger->records, JSON_THROW_ON_ERROR));

        // No logger: still fails closed.
        $settings = new RecordingInstanceSettings(['audit_kit.purge_older_than_days' => 0]);
        self::assertNull((new InstanceSettingsAuditKitConfigProvider($settings, new ConfiguredAuditKitConfigProvider(30)))->current()->purgeOlderThanDays);
    }

    public function testAStoreThatCannotBeReadFailsClosedAndLogsTheClassOnly(): void
    {
        $logger   = new RecordingLogger();
        $settings = new RecordingInstanceSettings([], new RuntimeException('secret-looking detail'));
        $config   = (new InstanceSettingsAuditKitConfigProvider($settings, new ConfiguredAuditKitConfigProvider(30, 250), $logger))->current();

        self::assertNull($config->purgeOlderThanDays);
        self::assertSame(250, $config->purgeBatchSize);
        self::assertSame(['exception_class' => RuntimeException::class], $logger->records[0][2]);
        self::assertStringNotContainsString('secret-looking', json_encode($logger->records, JSON_THROW_ON_ERROR));

        $quiet = new InstanceSettingsAuditKitConfigProvider($settings, new ConfiguredAuditKitConfigProvider(30));
        self::assertNull($quiet->current()->purgeOlderThanDays);
    }

    public function testDeclaredSettingsAndRuntimeKeys(): void
    {
        self::assertSame(AuditKitSettings::SETTINGS, AuditKitSettings::settings());
        self::assertSame(['purge_older_than_days', 'purge_batch_size'], AuditKitSettings::runtimeKeys());
    }

    public function testSectionDeclaresTheRuntimeFieldsOnly(): void
    {
        $section = new AuditKitRuntimeSettingsSection();
        self::assertSame('audit_kit', $section->getName());
        self::assertSame('NowoAuditKitBundle', $section->getTranslationDomain());
        self::assertSame('settings.audit_kit.label', $section->getLabel());
        self::assertSame('settings.audit_kit.intro', $section->getIntro());
        self::assertNotSame('', $section->getIcon());

        $fields = array_map(static fn (SettingField $field): string => $field->name, iterator_to_array($section->getFields(), false));
        self::assertSame(AuditKitSettings::runtimeKeys(), $fields);
    }

    public function testExtensionDefaultsToTheConfiguredProvider(): void
    {
        $container = new ContainerBuilder();
        (new NowoAuditKitExtension())->load([['user_class' => 'App\\Entity\\User', 'action_log' => ['purge' => ['older_than_days' => 12, 'batch_size' => 34]]]], $container);

        self::assertSame(ConfiguredAuditKitConfigProvider::class, (string) $container->getAlias(AuditKitConfigProviderInterface::class));
        self::assertSame([12, 34], $container->getDefinition(ConfiguredAuditKitConfigProvider::class)->getArguments());
        self::assertFalse($container->hasDefinition(AuditKitRuntimeSettingsSection::class));
        self::assertFalse($container->hasDefinition(InstanceSettingsAuditKitConfigProvider::class));
    }

    public function testExtensionOptsInToInstanceSettings(): void
    {
        $container = new ContainerBuilder();
        (new NowoAuditKitExtension())->load([['user_class' => 'App\\Entity\\User', 'runtime_settings' => ['source' => 'instance_settings']]], $container);

        self::assertSame(InstanceSettingsAuditKitConfigProvider::class, (string) $container->getAlias(AuditKitConfigProviderInterface::class));
        self::assertTrue($container->getDefinition(AuditKitRuntimeSettingsSection::class)->hasTag('nowo_instance_settings.section'));
    }

    public function testOptInWithoutTheBundleFailsTheBuild(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('instance-settings-bundle is not installed');
        (new NowoAuditKitExtension('Nowo\\Missing\\InstanceSettingsInterface'))->load([['user_class' => 'App\\Entity\\User', 'runtime_settings' => ['source' => 'instance_settings']]], new ContainerBuilder());
    }

    public function testEveryEnvOnlySettingIsAConfigurationKey(): void
    {
        $processed = (new Processor())->processConfiguration(new Configuration(), []);
        foreach (AuditKitSettings::SETTINGS as $setting) {
            $value = $processed;
            foreach (explode('.', $setting['config']) as $part) {
                self::assertArrayHasKey($part, $value, $setting['config']);
                $value = $value[$part];
            }
        }
    }
}
