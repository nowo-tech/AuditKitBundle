<?php

declare(strict_types=1);

namespace Nowo\AuditKitBundle\DependencyInjection;

use InvalidArgumentException;
use Monolog\LogRecord;
use Nowo\AuditKitBundle\ActionLog\AbstractActionLog;
use Nowo\AuditKitBundle\ActionLog\AbstractIdActionLog;
use Nowo\AuditKitBundle\ActionLog\Command\PurgeActionLogCommand;
use Nowo\AuditKitBundle\Blame\BlameIdResolverInterface;
use Nowo\AuditKitBundle\Blame\BlameValueResolverInterface;
use Nowo\AuditKitBundle\Blame\UserIdBlameValueResolver;
use Nowo\AuditKitBundle\Change\ChangeSetBuilder;
use Nowo\AuditKitBundle\Collation\ActionLogExactKeyColumns;
use Nowo\AuditKitBundle\Correlation\CorrelationConsoleSubscriber;
use Nowo\AuditKitBundle\Correlation\CorrelationContextProviderInterface;
use Nowo\AuditKitBundle\Correlation\CorrelationIdHolder;
use Nowo\AuditKitBundle\Correlation\CorrelationRequestSubscriber;
use Nowo\AuditKitBundle\Correlation\HttpClient\CorrelationHttpClient;
use Nowo\AuditKitBundle\Correlation\InboundCorrelationId;
use Nowo\AuditKitBundle\Correlation\Mailer\CorrelationMailerListener;
use Nowo\AuditKitBundle\Correlation\Messenger\CorrelationMiddleware;
use Nowo\AuditKitBundle\Correlation\Monolog\CorrelationLogProcessor;
use Nowo\AuditKitBundle\Doctrine\AuditableDoctrineListener;
use Nowo\AuditKitBundle\Doctrine\AuditableEntityListener;
use Nowo\AuditKitBundle\Model\AuditUserInterface;
use Nowo\AuditKitBundle\Profile\ProfileRegistry;
use Nowo\AuditKitBundle\Seal\AuditChainAnchorInterface;
use Nowo\AuditKitBundle\Seal\AuditChainReaderInterface;
use Nowo\AuditKitBundle\Seal\AuditChainVerifierInterface;
use Nowo\AuditKitBundle\Seal\AuditCheckpointWriterInterface;
use Nowo\AuditKitBundle\Seal\AuditRedactorInterface;
use Nowo\AuditKitBundle\Seal\AuditSealerInterface;
use Nowo\AuditKitBundle\Seal\AuditSealKeyProviderInterface;
use Nowo\AuditKitBundle\Seal\Command\AnchorAuditChainCommand;
use Nowo\AuditKitBundle\Seal\Command\SealAuditChainCommand;
use Nowo\AuditKitBundle\Seal\Command\VerifyAuditChainCommand;
use Nowo\AuditKitBundle\Seal\Dbal\DbalAuditChainAnchor;
use Nowo\AuditKitBundle\Seal\Dbal\DbalAuditChainReader;
use Nowo\AuditKitBundle\Seal\Dbal\DbalAuditChainVerifier;
use Nowo\AuditKitBundle\Seal\Dbal\DbalAuditCheckpointWriter;
use Nowo\AuditKitBundle\Seal\Dbal\DbalAuditRedactor;
use Nowo\AuditKitBundle\Seal\Dbal\DbalAuditSealer;
use Nowo\AuditKitBundle\Seal\Dbal\SealLock;
use Nowo\AuditKitBundle\Seal\Dbal\SealSchemaListener;
use Nowo\AuditKitBundle\Seal\Dbal\SealStore;
use Nowo\AuditKitBundle\Seal\Messenger\SealAuditChainHandler;
use Nowo\AuditKitBundle\Seal\Messenger\SealAuditChainMessage;
use Nowo\AuditKitBundle\Seal\Messenger\VerifyAuditChainHandler;
use Nowo\AuditKitBundle\Seal\Messenger\VerifyAuditChainMessage;
use Nowo\AuditKitBundle\Seal\NullAuditChain;
use Nowo\AuditKitBundle\Seal\SealActivation;
use Nowo\AuditKitBundle\Seal\SealFieldMap;
use Nowo\AuditKitBundle\Seal\SealSchema;
use Nowo\AuditKitBundle\Seal\Signing\Ed25519SealKeyProvider;
use Nowo\AuditKitBundle\Seal\Signing\HmacSealKeyProvider;
use Nowo\AuditKitBundle\Seal\SwitchableAuditChain;
use Nowo\AuditKitBundle\Settings\AuditKitConfigProviderInterface;
use Nowo\AuditKitBundle\Settings\AuditKitRuntimeSettingsSection;
use Nowo\AuditKitBundle\Settings\ConfiguredAuditKitConfigProvider;
use Nowo\AuditKitBundle\Settings\InstanceSettingsAuditKitConfigProvider;
use Nowo\AuditKitBundle\Timeline\TimelineMerger;
use Nowo\AuditKitBundle\Timeline\TimelineSourceInterface;
use Nowo\CorrelationContract\CorrelationIdProviderInterface;
use Nowo\CorrelationContract\NullCorrelationIdProvider;
use Nowo\InstanceSettingsBundle\NowoInstanceSettingsBundle;
use Nowo\InstanceSettingsBundle\Settings\InstanceSettingsInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\Argument\TaggedIteratorArgument;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Extension\Extension;
use Symfony\Component\DependencyInjection\Extension\PrependExtensionInterface;
use Symfony\Component\DependencyInjection\Loader\YamlFileLoader;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Mailer\Event\MessageEvent;
use Symfony\Component\Messenger\Middleware\MiddlewareInterface;
use Symfony\Component\Security\Core\User\UserInterface;

use function array_diff_key;
use function array_keys;
use function array_map;
use function array_values;
use function class_exists;
use function interface_exists;
use function is_array;
use function is_bool;
use function is_string;
use function ltrim;
use function sprintf;

/** Loads bundle parameters and services from processed configuration. */
final class NowoAuditKitExtension extends Extension implements PrependExtensionInterface
{
    /**
     * @param string $instanceSettingsInterface InstanceSettings interface (overridable in tests)
     */
    public function __construct(
        private readonly string $instanceSettingsInterface = InstanceSettingsInterface::class,
    ) {
    }

    /** Doctrine mapping name registered for {@see AbstractActionLog}. */
    public const ACTION_LOG_MAPPING = 'NowoAuditKitActionLog';

    /** Since 2.2: fallback `CorrelationIdProviderInterface` service (see {@see Compiler\CorrelationProviderPass}). */
    public const NULL_CORRELATION_PROVIDER = 'nowo_audit_kit.correlation.null_provider';

    /** Since 2.2: Messenger middleware id to add to a bus `middleware` list. */
    public const MESSENGER_MIDDLEWARE = 'nowo_audit_kit.correlation.messenger_middleware';

    /** Since 2.2: tag of the timeline sources merged by {@see TimelineMerger}. */
    public const TIMELINE_SOURCE_TAG = 'nowo_audit_kit.timeline_source';

    /** Since 2.2: Monolog 3 record class (the log processor is registered only when it exists). */
    public const MONOLOG_RECORD_CLASS = LogRecord::class;

    /** Since 2.2: Mailer event (the mailer listener is registered only when it exists). */
    public const MAILER_MESSAGE_EVENT = MessageEvent::class;

    /** Since 2.2: Messenger middleware interface (the middleware is registered only when it exists). */
    public const MESSENGER_MIDDLEWARE_INTERFACE = MiddlewareInterface::class;

    /** Since 2.4.0: default of the documented runtime-switch variable (`%env(bool:AUDIT_SEAL_ACTIVE)%`). */
    public const SEAL_ACTIVE_ENV_DEFAULT = 'env(AUDIT_SEAL_ACTIVE)';

    /** Since 2.3: Symfony Lock factory (sealing needs it). */
    public const LOCK_FACTORY_CLASS = LockFactory::class;

    /** Maps {@see AuditUserInterface} (BlameableTrait association target) to the default profile user class. */
    public function prepend(ContainerBuilder $container): void
    {
        if (!$container->hasExtension('doctrine')) {
            return;
        }

        // Since 2.4.0: the sealing node is left out here. Env values ("%env(bool:...)%") are not placeholders yet while
        // extensions prepend, so a boolean node would reject them; load() validates sealing with placeholders resolved.
        $configs = array_map(static fn (array $config): array => array_diff_key($config, ['sealing' => true]), $container->getExtensionConfig(Configuration::ALIAS));
        $config  = $this->processConfiguration(new Configuration(), $configs);
        $this->prependActionLogMapping($config['action_log'], $container);

        $userClass = $config['profiles'][$this->resolveDefaultProfileName($config)]['user_class'] ?? null;
        if (!is_string($userClass) || $userClass === '') {
            $userClass = $this->findAuthKitUserClass($container);
        }

        // Since 1.14 user_class may be an interface (blame_mode "id"): an interface is not a Doctrine target.
        if ($userClass === null || interface_exists($userClass)) {
            return;
        }

        $container->prependExtensionConfig('doctrine', [
            'orm' => [
                'resolve_target_entities' => [
                    AuditUserInterface::class => $userClass,
                ],
            ],
        ]);
    }

    /** Registers parameters and loads service definitions from YAML. */
    /**
     * REQ-SEC-006: declare actor_id / subject_id of every id-mode action log, so a host's
     * nowo:migrations:check-key-collations asserts their binary NO PAD collation against its real schema. The
     * contract comes from nowo-tech/migrations-kit-contracts (interfaces and value objects, no dependencies beyond
     * PHP); the check itself lives in MigrationsKitBundle, which only the host needs. A host without it simply never
     * reads the tag.
     */
    private function registerExactKeyColumns(ContainerBuilder $container): void
    {
        $container->register(ActionLogExactKeyColumns::class, ActionLogExactKeyColumns::class)
            ->setArguments([new Reference('doctrine')])
            ->addTag('nowo_migrations_kit.exact_key_columns');
    }

    public function load(array $configs, ContainerBuilder $container): void
    {
        $configuration = new Configuration();
        $config        = $this->processConfiguration($configuration, $configs);

        $defaultProfileName = $this->resolveDefaultProfileName($config);
        if (!isset($config['profiles'][$defaultProfileName])) {
            throw new InvalidArgumentException(sprintf('The "nowo_audit_kit.default_profile" value "%s" does not match any configured profile.', $defaultProfileName));
        }

        $profiles = $config['profiles'];
        $this->resolveMissingUserClasses($profiles, $defaultProfileName, $container, $config['blame_mode']);
        $this->assertUniqueUserClasses($profiles);

        $defaultProfile = $profiles[$defaultProfileName];

        $container->setParameter('nowo_audit_kit.default_profile', $defaultProfileName);
        $container->setParameter('nowo_audit_kit.profiles', $profiles);
        $container->setParameter('nowo_audit_kit.enabled', $defaultProfile['enabled']);
        $container->setParameter('nowo_audit_kit.user_class', $defaultProfile['user_class']);
        $container->setParameter('nowo_audit_kit.fields', $defaultProfile['fields']);
        $container->setParameter('nowo_audit_kit.timestamp_type', $defaultProfile['timestamp_type']);
        $container->setParameter('nowo_audit_kit.blameable', $defaultProfile['blameable']);
        $container->setParameter('nowo_audit_kit.timestampable', $defaultProfile['timestampable']);
        $container->setParameter('nowo_audit_kit.auditable_entities', $this->auditableEntities($config['auditable_entities']));
        $container->setParameter('nowo_audit_kit.attribute_opt_in', $config['attribute_opt_in']);
        $container->setParameter('nowo_audit_kit.blame_mode', $config['blame_mode']);

        $loader = new YamlFileLoader($container, new FileLocator(__DIR__ . '/../Resources/config'));
        $loader->load('services.yaml');

        if ($config['blame_mode'] === 'id') {
            // Kept for hosts that type-hint the 1.14 port; the listener uses the id-only ports below (since 1.15).
            $container->setAlias(BlameValueResolverInterface::class, UserIdBlameValueResolver::class);

            // Since 1.15: the framework-free ports drive id mode. No security user, no ObjectManager; the host can
            // alias CurrentActorProviderInterface / BlameIdResolverInterface to its own services.
            // Since 2.0 BlamePortsPass fails the build on a host override of the 1.14 ports that the id mode no longer reads.
            $container->getDefinition(AuditableEntityListener::class)
                ->setArgument('$currentUserResolver', null)
                ->setArgument('$blameValueResolver', null)
                ->setArgument('$blameIdResolver', new Reference(BlameIdResolverInterface::class));
        }

        $this->registerConfigProvider($container, $config['runtime_settings']['source'], $config['action_log']['purge']);
        $this->loadActionLog($config['action_log'], $container);
        $this->registerExactKeyColumns($container);
        $this->loadChanges($config['action_log']['changes'], $container);
        $this->loadCorrelation($config['correlation'], $container);
        $this->loadTimeline($container);
        $this->loadSealing($config['sealing'], $container);

        $registry = new ProfileRegistry($profiles, $defaultProfileName);

        if (!$registry->hasEnabledProfile()) {
            $container->removeDefinition(AuditableEntityListener::class);
            $container->removeDefinition(AuditableDoctrineListener::class);
        }
    }

    /**
     * Since 1.13: the classes of `auditable_entities`, each an existing class or interface, once.
     *
     * @param list<string> $classes
     *
     * @return list<class-string>
     */
    private function auditableEntities(array $classes): array
    {
        $valid = [];
        foreach ($classes as $class) {
            $class = ltrim($class, '\\');
            if (!class_exists($class) && !interface_exists($class)) {
                throw new InvalidArgumentException(sprintf('The "nowo_audit_kit.auditable_entities" entry "%s" is not an existing class or interface.', $class));
            }
            $valid[$class] = true;
        }

        return array_keys($valid);
    }

    /**
     * Resolves the default profile after every configuration file has been merged, so a later file
     * (e.g. `when@prod`) that only adds profiles does not override an explicit `default_profile`.
     *
     * @param array<string, mixed> $config
     */
    private function resolveDefaultProfileName(array $config): string
    {
        $name = $config['default_profile'] ?? null;
        if (is_string($name) && $name !== '') {
            return $name;
        }

        $first = is_array($config['profiles'] ?? null) ? array_key_first($config['profiles']) : null;

        return $first === null ? 'default' : (string) $first;
    }

    /**
     * Maps the {@see AbstractActionLog} mapped superclass (outside the host mapping paths) on the default entity
     * manager when the action log is enabled; `action_log.register_mapping: false` leaves it to the host.
     *
     * Since 1.14 `action_log.mapping: xml` registers the shipped XML mapping instead of the attributes.
     *
     * @param array{entity_class: ?string, register_mapping: bool, mapping: string} $config
     */
    private function prependActionLogMapping(array $config, ContainerBuilder $container): void
    {
        if (!is_string($config['entity_class']) || $config['entity_class'] === '' || !$config['register_mapping']) {
            return;
        }

        $xml = $config['mapping'] === 'xml';

        $container->prependExtensionConfig('doctrine', [
            'orm' => [
                'mappings' => [
                    self::ACTION_LOG_MAPPING => [
                        'type'      => $xml ? 'xml' : 'attribute',
                        'is_bundle' => false,
                        'dir'       => $xml ? self::actionLogXmlMappingDir() : __DIR__ . '/../ActionLog',
                        'prefix'    => 'Nowo\\AuditKitBundle\\ActionLog',
                    ],
                ],
            ],
        ]);
    }

    /** Since 1.14: directory of the XML mapping of the action log superclasses (for hosts mapping them themselves). */
    public static function actionLogXmlMappingDir(): string
    {
        return __DIR__ . '/../Resources/config/doctrine/action_log';
    }

    /**
     * 2.5 (REQ-RUNTIME-004): the settings port. {@see ConfiguredAuditKitConfigProvider} reads the processed
     * configuration (an `%env()%` value is resolved at runtime, never decided here); with
     * `runtime_settings.source: instance_settings` the Instance Settings provider and its `audit_kit` section are
     * registered on top of it. The alias is set here, so a host alias in its own services wins.
     *
     * @param array{older_than_days: int, batch_size: int} $purge
     */
    private function registerConfigProvider(ContainerBuilder $container, string $source, array $purge): void
    {
        $container->setDefinition(ConfiguredAuditKitConfigProvider::class, new Definition(ConfiguredAuditKitConfigProvider::class, [
            $purge['older_than_days'],
            $purge['batch_size'],
        ]));
        $default = ConfiguredAuditKitConfigProvider::class;
        if ($source === 'instance_settings') {
            if (!interface_exists($this->instanceSettingsInterface)) {
                throw new InvalidConfigurationException('nowo_audit_kit.runtime_settings.source is "instance_settings", but nowo-tech/instance-settings-bundle is not installed. Install and enable it, or use source "config".');
            }
            $container->setDefinition(InstanceSettingsAuditKitConfigProvider::class, new Definition(InstanceSettingsAuditKitConfigProvider::class, [
                new Reference(InstanceSettingsInterface::class),
                new Reference(ConfiguredAuditKitConfigProvider::class),
                new Reference('logger', ContainerInterface::NULL_ON_INVALID_REFERENCE),
            ]));
            $container->setDefinition(AuditKitRuntimeSettingsSection::class, (new Definition(AuditKitRuntimeSettingsSection::class))->addTag(NowoInstanceSettingsBundle::SECTION_TAG));
            $default = InstanceSettingsAuditKitConfigProvider::class;
        }
        $container->setAlias(AuditKitConfigProviderInterface::class, $default)->setPublic(true);
    }

    /**
     * Registers the action log recorder and purge command when `action_log.entity_class` is set.
     *
     * Since 2.0 `flush_mode` defaults to `isolated`; an explicit `host` keeps the 1.x behaviour (no probe, no notice).
     *
     * @param array{entity_class: ?string, register_mapping: bool, scope_context_key: ?string, capture_ip: bool, flush_mode: string, changes: array<string, mixed>, purge: array{older_than_days: int, batch_size: int, actions: list<string>}} $config
     */
    private function loadActionLog(array $config, ContainerBuilder $container): void
    {
        $entityClass = $config['entity_class'];
        $enabled     = is_string($entityClass) && $entityClass !== '';
        $container->setParameter('nowo_audit_kit.action_log.enabled', $enabled);
        if (!$enabled) {
            return;
        }

        if (!is_subclass_of($entityClass, AbstractActionLog::class) && !is_subclass_of($entityClass, AbstractIdActionLog::class)) {
            throw new InvalidArgumentException(sprintf('The "nowo_audit_kit.action_log.entity_class" value "%s" must be an existing class extending "%s" or "%s".', $entityClass, AbstractActionLog::class, AbstractIdActionLog::class));
        }

        $container->setParameter('nowo_audit_kit.action_log.entity_class', $entityClass);
        $container->setParameter('nowo_audit_kit.action_log.scope_context_key', $config['scope_context_key']);
        $container->setParameter('nowo_audit_kit.action_log.capture_ip', $config['capture_ip']);
        $container->setParameter('nowo_audit_kit.action_log.flush_mode', $config['flush_mode']);
        $container->setParameter('nowo_audit_kit.action_log.purge.older_than_days', $config['purge']['older_than_days']);
        $container->setParameter('nowo_audit_kit.action_log.purge.batch_size', $config['purge']['batch_size']);
        $container->setParameter('nowo_audit_kit.action_log.purge.actions', $config['purge']['actions']);

        $loader = new YamlFileLoader($container, new FileLocator(__DIR__ . '/../Resources/config'));
        $loader->load('action_log.yaml');
    }

    /**
     * Since 2.2: the configured {@see ChangeSetBuilder}.
     *
     * @param array{secret_fields: list<string>, secret_pattern: string, max_string_length: int, max_bytes: int} $config
     */
    private function loadChanges(array $config, ContainerBuilder $container): void
    {
        $container->register(ChangeSetBuilder::class, ChangeSetBuilder::class)
            ->setArguments([$config['secret_fields'], $config['secret_pattern'], $config['max_string_length'], $config['max_bytes']]);
    }

    /**
     * Since 2.2: correlation id services. The fallback provider (null) is always registered and bound by
     * {@see Compiler\CorrelationProviderPass} only when nothing else binds the interface; `provider: true` binds the
     * bundle's {@see CorrelationIdHolder} and registers its listeners. The Messenger middleware, the log processor and the
     * outgoing-request decorator exist only when their package is installed.
     *
     * @param array{provider: bool, header_name: string, inbound_headers: list<string>, inbound_trusted_proxies_only: bool, response_header_paths: list<string>, messenger_child_ids: bool, http_client: bool, mailer: bool, monolog: bool} $config
     */
    private function loadCorrelation(array $config, ContainerBuilder $container): void
    {
        $container->register(self::NULL_CORRELATION_PROVIDER, NullCorrelationIdProvider::class);
        $provider = new Reference(CorrelationIdProviderInterface::class);

        if ($config['provider']) {
            $container->register(CorrelationIdHolder::class, CorrelationIdHolder::class)
                ->addTag('kernel.reset', ['method' => 'reset']);
            $container->setAlias(CorrelationIdProviderInterface::class, CorrelationIdHolder::class);
            $container->setAlias(CorrelationContextProviderInterface::class, CorrelationIdHolder::class);
            $container->register(InboundCorrelationId::class, InboundCorrelationId::class)
                ->setArguments([$config['inbound_headers'], $config['inbound_trusted_proxies_only']]);
            $container->register(CorrelationRequestSubscriber::class, CorrelationRequestSubscriber::class)
                ->setArguments([new Reference(CorrelationIdHolder::class), new Reference(InboundCorrelationId::class), $config['response_header_paths'], $config['header_name']])
                ->addTag('kernel.event_subscriber');
            $container->register(CorrelationConsoleSubscriber::class, CorrelationConsoleSubscriber::class)
                ->setArguments([new Reference(CorrelationIdHolder::class)])
                ->addTag('kernel.event_subscriber');
        }

        if (interface_exists(self::MESSENGER_MIDDLEWARE_INTERFACE)) {
            $container->register(self::MESSENGER_MIDDLEWARE, CorrelationMiddleware::class)
                ->setArguments([$provider, $config['messenger_child_ids']]);
        }

        if ($config['monolog'] && class_exists(self::MONOLOG_RECORD_CLASS)) {
            $container->register(CorrelationLogProcessor::class, CorrelationLogProcessor::class)
                ->setArguments([$provider])
                ->addTag('monolog.processor');
        }

        if ($config['mailer'] && class_exists(self::MAILER_MESSAGE_EVENT)) {
            $container->register(CorrelationMailerListener::class, CorrelationMailerListener::class)
                ->setArguments([$provider, $config['header_name']])
                ->addTag('kernel.event_listener', ['event' => self::MAILER_MESSAGE_EVENT, 'priority' => 255]);
        }

        // Without symfony/http-client there is no `http_client` service and the decorator is dropped.
        if ($config['http_client']) {
            $container->register(CorrelationHttpClient::class, CorrelationHttpClient::class)
                ->setDecoratedService('http_client', null, 0, ContainerInterface::IGNORE_ON_INVALID_REFERENCE)
                ->setArguments([new Reference('.inner'), $provider, $config['header_name']]);
        }
    }

    /**
     * Since 2.3: the hash chain. Every port is always resolvable: {@see NullAuditChain} while `sealing.enabled` is off,
     * {@see SwitchableAuditChain} over the DBAL services when it is on (which needs the action log and symfony/lock);
     * since 2.4.0 that one follows the runtime switch `sealing.active`.
     *
     * @param array{enabled: bool|string, active: bool|string, table_prefix: string, batch_size: int, settle_seconds: int, lookback_ids: int, start_after_id: ?int, unsealed_grace_seconds: int, verify_batch_size: int, lock_factory: string, lock_key: ?string, lock_ttl: int, lock_wait_seconds: int, fields: array{plain: list<string>, keys: list<string>, personal: list<string>}, signing: array{algorithm: string, key: ?string, key_id: string, service: ?string, allow_unsigned: bool}} $config
     */
    private function loadSealing(array $config, ContainerBuilder $container): void
    {
        if (!is_bool($config['enabled'])) {
            throw new InvalidArgumentException('"nowo_audit_kit.sealing.enabled" is read when the container is compiled, so it cannot come from an env var (an env placeholder would always count as true). Set it to a literal true / false and switch the chain at runtime with "nowo_audit_kit.sealing.active: \'%env(bool:AUDIT_SEAL_ACTIVE)%\'".');
        }

        $container->setParameter('nowo_audit_kit.sealing.enabled', $config['enabled']);
        $container->register(NullAuditChain::class, NullAuditChain::class);
        $ports = [
            AuditSealerInterface::class           => DbalAuditSealer::class,
            AuditChainVerifierInterface::class    => DbalAuditChainVerifier::class,
            AuditCheckpointWriterInterface::class => DbalAuditCheckpointWriter::class,
            AuditRedactorInterface::class         => DbalAuditRedactor::class,
            AuditChainReaderInterface::class      => DbalAuditChainReader::class,
            AuditChainAnchorInterface::class      => DbalAuditChainAnchor::class,
        ];

        if (!$config['enabled']) {
            foreach (array_keys($ports) as $port) {
                $container->setAlias($port, NullAuditChain::class);
            }
            $this->wirePurgeCheckpoints($container);

            return;
        }

        if ($container->getParameter('nowo_audit_kit.action_log.enabled') !== true) {
            throw new InvalidArgumentException('"nowo_audit_kit.sealing.enabled" needs the action log: set "nowo_audit_kit.action_log.entity_class".');
        }

        if (!class_exists(self::LOCK_FACTORY_CLASS)) {
            throw new InvalidArgumentException('"nowo_audit_kit.sealing.enabled" needs symfony/lock: composer require symfony/lock.'); // @codeCoverageIgnore
        }

        $prefix = $config['table_prefix'];
        $container->register(SealSchema::class, SealSchema::class)->setArguments([$prefix]);
        $container->register(SealFieldMap::class, SealFieldMap::class)
            ->setArguments([$config['fields']['plain'], $config['fields']['keys'], $config['fields']['personal']]);
        $container->register(SealStore::class, SealStore::class)->setArguments([
            new Reference('doctrine'),
            '%nowo_audit_kit.action_log.entity_class%',
            new Reference(SealSchema::class),
            new Reference(SealFieldMap::class),
            new Reference(ClockInterface::class, ContainerInterface::NULL_ON_INVALID_REFERENCE),
        ]);
        $container->register(SealLock::class, SealLock::class)->setArguments([
            new Reference($config['lock_factory']),
            $config['lock_key'] ?? SealLock::RESOURCE . $prefix,
            $config['lock_ttl'],
            $config['lock_wait_seconds'],
        ]);

        $store      = new Reference(SealStore::class);
        $lock       = new Reference(SealLock::class);
        $dispatcher = new Reference('event_dispatcher', ContainerInterface::NULL_ON_INVALID_REFERENCE);
        $logger     = new Reference('logger', ContainerInterface::NULL_ON_INVALID_REFERENCE);
        $keys       = $this->sealKeyProvider($config['signing'], $container);
        $container->register(DbalAuditSealer::class, DbalAuditSealer::class)
            ->setArguments([$store, $lock, $config['batch_size'], $config['settle_seconds'], $config['lookback_ids'], $config['start_after_id'], $config['unsealed_grace_seconds']]);
        $container->register(DbalAuditChainVerifier::class, DbalAuditChainVerifier::class)
            ->setArguments([$store, $config['verify_batch_size'], $dispatcher, $logger, $keys, $config['settle_seconds'], $config['lookback_ids'], $config['start_after_id'], $config['unsealed_grace_seconds']]);
        $container->register(DbalAuditCheckpointWriter::class, DbalAuditCheckpointWriter::class)->setArguments([$store, $lock, $keys, new Reference(SealActivation::class)]);
        $container->register(DbalAuditRedactor::class, DbalAuditRedactor::class)->setArguments([$store, $lock, $keys, new Reference(SealActivation::class)]);
        $container->register(DbalAuditChainReader::class, DbalAuditChainReader::class)->setArguments([$store, $config['start_after_id']]);
        $container->register(DbalAuditChainAnchor::class, DbalAuditChainAnchor::class)
            ->setArguments([$store, $keys, $dispatcher, $logger]);
        // ZES-AK-I1: the documented variable gets a default ("true", like `sealing.active`), so an unset
        // AUDIT_SEAL_ACTIVE does not break every service that injects a port; a host parameter wins.
        if (!$container->hasParameter(self::SEAL_ACTIVE_ENV_DEFAULT)) {
            $container->setParameter(self::SEAL_ACTIVE_ENV_DEFAULT, 'true');
        }
        $container->register(SealActivation::class, SealActivation::class)->setArguments([
            $config['active'],
            $keys instanceof Reference,
            $container->hasParameter('kernel.debug') ? '%kernel.debug%' : false,
            $config['signing']['allow_unsigned'],
        ]);
        $container->register(SwitchableAuditChain::class, SwitchableAuditChain::class)->setArguments([
            new Reference(SealActivation::class),
            ...array_map(static fn (string $service): Reference => new Reference($service), array_values($ports)),
            $logger,
        ]);
        foreach (array_keys($ports) as $port) {
            $container->setAlias($port, SwitchableAuditChain::class);
        }

        $reader   = new Reference(AuditChainReaderInterface::class);
        $commands = [
            SealAuditChainCommand::class   => [SealAuditChainCommand::NAME, [new Reference(AuditSealerInterface::class)]],
            VerifyAuditChainCommand::class => [VerifyAuditChainCommand::NAME, [new Reference(AuditChainVerifierInterface::class), $reader]],
            AnchorAuditChainCommand::class => [AnchorAuditChainCommand::NAME, [new Reference(AuditChainAnchorInterface::class), $reader]],
        ];
        foreach ($commands as $class => [$name, $arguments]) {
            $container->register($class, $class)
                ->setArguments($arguments)
                ->addTag('console.command', ['command' => $name]);
        }

        if (interface_exists(self::MESSENGER_MIDDLEWARE_INTERFACE)) {
            $container->register(SealAuditChainHandler::class, SealAuditChainHandler::class)
                ->setArguments([new Reference(AuditSealerInterface::class)])
                ->addTag('messenger.message_handler', ['handles' => SealAuditChainMessage::class]);
            $container->register(VerifyAuditChainHandler::class, VerifyAuditChainHandler::class)
                ->setArguments([new Reference(AuditChainVerifierInterface::class)])
                ->addTag('messenger.message_handler', ['handles' => VerifyAuditChainMessage::class]);
        }

        $container->register(SealSchemaListener::class, SealSchemaListener::class)
            ->setArguments([new Reference(SealSchema::class), '%nowo_audit_kit.action_log.entity_class%'])
            ->addTag('doctrine.event_listener', ['event' => 'postGenerateSchema']);

        $this->wirePurgeCheckpoints($container);
    }

    /** Since 2.3: the purge command writes its checkpoint through the port (a no-op while sealing is off). */
    private function wirePurgeCheckpoints(ContainerBuilder $container): void
    {
        if ($container->hasDefinition(PurgeActionLogCommand::class)) {
            $container->getDefinition(PurgeActionLogCommand::class)->setArgument('$checkpoints', new Reference(AuditCheckpointWriterInterface::class));
        }
    }

    /**
     * @param array{algorithm: string, key: ?string, key_id: string, service: ?string, allow_unsigned: bool} $signing
     */
    private function sealKeyProvider(array $signing, ContainerBuilder $container): ?Reference
    {
        if ($signing['service'] !== null) {
            return new Reference($signing['service']);
        }

        $classes = ['hmac-sha256' => HmacSealKeyProvider::class, 'ed25519' => Ed25519SealKeyProvider::class];
        if (!isset($classes[$signing['algorithm']])) {
            return null;
        }

        if ($signing['key'] === null || $signing['key'] === '') {
            throw new InvalidArgumentException(sprintf('"nowo_audit_kit.sealing.signing.key" is required with the "%s" algorithm.', $signing['algorithm']));
        }

        $container->register(AuditSealKeyProviderInterface::class, $classes[$signing['algorithm']])
            ->setArguments([$signing['key'], $signing['key_id']]);

        return new Reference(AuditSealKeyProviderInterface::class);
    }

    /** Since 2.2: the {@see TimelineMerger} over every service tagged {@see self::TIMELINE_SOURCE_TAG}. */
    private function loadTimeline(ContainerBuilder $container): void
    {
        $container->registerForAutoconfiguration(TimelineSourceInterface::class)->addTag(self::TIMELINE_SOURCE_TAG);
        $container->register(TimelineMerger::class, TimelineMerger::class)
            ->setArguments([new TaggedIteratorArgument(self::TIMELINE_SOURCE_TAG)]);
    }

    public function getAlias(): string
    {
        return Configuration::ALIAS;
    }

    /** Same fallback as {@see resolveMissingUserClasses()}, read from the raw AuthKit configuration at prepend time. */
    private function findAuthKitUserClass(ContainerBuilder $container): ?string
    {
        foreach (array_reverse($container->getExtensionConfig('nowo_auth_kit')) as $authConfig) {
            $candidate = $authConfig['user_class'] ?? null;
            if (!is_string($candidate) && is_array($authConfig['profiles'] ?? null)) {
                $profileName = $authConfig['default_profile'] ?? array_key_first($authConfig['profiles']);
                $candidate   = $authConfig['profiles'][$profileName]['user_class'] ?? null;
            }

            if (is_string($candidate) && $candidate !== '') {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * @param array<string, array<string, mixed>> $profiles
     */
    private function resolveMissingUserClasses(array &$profiles, string $defaultProfileName, ContainerBuilder $container, string $blameMode): void
    {
        if ('' === ($profiles[$defaultProfileName]['user_class'] ?? '') && $container->hasParameter('nowo_auth_kit.user_class')) {
            $profiles[$defaultProfileName]['user_class'] = $container->getParameter('nowo_auth_kit.user_class');
        }

        // Since 1.14: a profile that needs no entity reference (blame_mode "id", or no blame) matches any security user.
        foreach ($profiles as $name => $profile) {
            if ('' === ($profile['user_class'] ?? '') && ($blameMode === 'id' || $profile['blameable'] === false)) {
                $profiles[$name]['user_class'] = UserInterface::class;
            }
        }
    }

    /**
     * @param array<string, array<string, mixed>> $profiles
     */
    private function assertUniqueUserClasses(array $profiles): void
    {
        $seen = [];

        foreach ($profiles as $name => $profile) {
            if ('' === ($profile['user_class'] ?? '')) {
                throw new InvalidArgumentException(sprintf('The "nowo_audit_kit.profiles.%s.user_class" configuration value is required.', $name));
            }

            $userClass = $profile['user_class'];
            if (isset($seen[$userClass])) {
                throw new InvalidArgumentException(sprintf('Duplicate user_class "%s" in profiles "%s" and "%s".', $userClass, $seen[$userClass], $name));
            }

            $seen[$userClass] = $name;
        }
    }
}
