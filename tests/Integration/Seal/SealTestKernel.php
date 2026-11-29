<?php

declare(strict_types=1);

namespace Nowo\AuditKitBundle\Tests\Integration\Seal;

use Doctrine\Bundle\DoctrineBundle\DoctrineBundle;
use Nowo\AuditKitBundle\ActionLog\ActionLogRecorder;
use Nowo\AuditKitBundle\NowoAuditKitBundle;
use Nowo\AuditKitBundle\Seal\AuditChainAnchorInterface;
use Nowo\AuditKitBundle\Seal\AuditChainReaderInterface;
use Nowo\AuditKitBundle\Seal\AuditChainVerifierInterface;
use Nowo\AuditKitBundle\Seal\AuditCheckpointWriterInterface;
use Nowo\AuditKitBundle\Seal\AuditRedactorInterface;
use Nowo\AuditKitBundle\Seal\AuditSealerInterface;
use Nowo\AuditKitBundle\Seal\Dbal\DbalAuditChainAnchor;
use Nowo\AuditKitBundle\Seal\Dbal\DbalAuditChainReader;
use Nowo\AuditKitBundle\Seal\Dbal\DbalAuditChainVerifier;
use Nowo\AuditKitBundle\Seal\Dbal\DbalAuditCheckpointWriter;
use Nowo\AuditKitBundle\Seal\Dbal\DbalAuditRedactor;
use Nowo\AuditKitBundle\Seal\Dbal\DbalAuditSealer;
use Nowo\AuditKitBundle\Seal\Dbal\SealStore;
use Nowo\AuditKitBundle\Seal\Event\AuditChainAnchoredEvent;
use Nowo\AuditKitBundle\Seal\Event\AuditChainBrokenEvent;
use Nowo\AuditKitBundle\Seal\Event\AuditChainVerifiedEvent;
use Nowo\AuditKitBundle\Seal\Signing\HmacSealKeyProvider;
use Nowo\AuditKitBundle\Tests\Integration\Kernel\Entity\KernelActionLog;
use Nowo\AuditKitBundle\Tests\Integration\Kernel\Entity\KernelUser;
use Nowo\AuditKitBundle\Tests\Integration\Kernel\Repository\KernelActionLogRepository;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/**
 * Real kernel with the hash chain on (`sealing.enabled: true`) over the kernel action log on in-memory SQLite. The seal
 * lock factory is an in-memory store (public as `test.seal_lock_factory`) so a test can hold the lock as another
 * process would. A DBAL middleware ({@see FailingSealWrites}) injects storage errors on seal writes.
 */
final class SealTestKernel extends Kernel
{
    use MicroKernelTrait;

    /**
     * @param array<string, mixed> $sealing overrides of `nowo_audit_kit.sealing`
     * @param bool $withActionLog false configures no action log entity
     * @param string|null $databaseUrl a real database (Database suite) instead of in-memory SQLite
     * @param bool $debug kernel.debug (false: the production guard of an unsigned chain applies)
     * @param array<string, string> $parameters container parameters a host defines (for example `env(AUDIT_SEAL_ACTIVE)`)
     */
    public function __construct(
        private readonly array $sealing = [],
        private readonly bool $withActionLog = true,
        private readonly ?string $databaseUrl = null,
        bool $debug = false,
        private readonly array $parameters = [],
    ) {
        parent::__construct('seal' . substr(md5(serialize([$sealing, $withActionLog, $databaseUrl, $debug, $parameters])), 0, 10), $debug);
    }

    public function registerBundles(): iterable
    {
        yield new FrameworkBundle();
        yield new DoctrineBundle();
        yield new NowoAuditKitBundle();
    }

    public function getProjectDir(): string
    {
        return __DIR__;
    }

    public function getCacheDir(): string
    {
        return sys_get_temp_dir() . '/nowo-audit-kit-seal-kernel/cache/' . $this->environment;
    }

    public function getLogDir(): string
    {
        return sys_get_temp_dir() . '/nowo-audit-kit-seal-kernel/log';
    }

    protected function configureContainer(ContainerBuilder $container): void
    {
        foreach ($this->parameters as $name => $value) {
            $container->setParameter($name, $value);
        }
        $container->loadFromExtension('framework', [
            'secret'               => 'test',
            'test'                 => true,
            'http_method_override' => false,
            'php_errors'           => ['log' => true],
            'messenger'            => ['default_bus' => 'seal.bus', 'buses' => ['seal.bus' => []]],
        ]);
        $container->loadFromExtension('doctrine', [
            'dbal' => $this->databaseUrl === null ? ['driver' => 'pdo_sqlite', 'memory' => true] : ['url' => $this->databaseUrl],
            'orm'  => [
                'mappings' => [
                    'AuditKitTest' => [
                        'type'   => 'attribute',
                        'dir'    => __DIR__ . '/../Kernel/Entity',
                        'prefix' => 'Nowo\\AuditKitBundle\\Tests\\Integration\\Kernel\\Entity',
                    ],
                ],
            ],
        ]);
        $container->loadFromExtension('nowo_audit_kit', [
            'user_class' => KernelUser::class,
            'action_log' => $this->withActionLog ? ['entity_class' => KernelActionLog::class, 'flush_mode' => ActionLogRecorder::FLUSH_ISOLATED] : [],
            // Unsigned chains are allowed by default here (kernel.debug is false); the production guard has its own tests.
            'sealing' => ['signing' => (array) ($this->sealing['signing'] ?? []) + ['allow_unsigned' => true]] + $this->sealing + [
                'enabled'           => true,
                'settle_seconds'    => 0,
                'lock_factory'      => 'test.seal_lock_factory',
                'lock_wait_seconds' => 0,
            ],
        ]);

        $container->register(KernelActionLogRepository::class)
            ->setAutowired(true)
            ->addTag('doctrine.repository_service');
        $container->register('test.seal_lock_store', InMemoryStore::class);
        $container->register('test.seal_lock_factory', LockFactory::class)
            ->setArguments([new Reference('test.seal_lock_store')])
            ->setPublic(true);
        $container->register('test.seal_key_provider', HmacSealKeyProvider::class)
            ->setArguments([str_repeat('t', 32), 'svc']);
        $container->register(SealFaults::class, SealFaults::class)->setPublic(true);
        $container->register(FailingSealWrites::class, FailingSealWrites::class)
            ->setArguments([new Reference(SealFaults::class)])
            ->addTag('doctrine.middleware');
        $container->register(SealEventRecorder::class, SealEventRecorder::class)
            ->setPublic(true)
            ->addTag('kernel.event_listener', ['event' => AuditChainVerifiedEvent::class, 'method' => 'record'])
            ->addTag('kernel.event_listener', ['event' => AuditChainBrokenEvent::class, 'method' => 'record'])
            ->addTag('kernel.event_listener', ['event' => AuditChainAnchoredEvent::class, 'method' => 'record']);

        foreach ([
            'sealer'      => AuditSealerInterface::class,
            'verifier'    => AuditChainVerifierInterface::class,
            'checkpoints' => AuditCheckpointWriterInterface::class,
            'redactor'    => AuditRedactorInterface::class,
            'reader'      => AuditChainReaderInterface::class,
            'anchor'      => AuditChainAnchorInterface::class,
        ] as $name => $port) {
            $container->setAlias('test.seal.' . $name, $port)->setPublic(true);
        }
        $container->setAlias('test.seal.bus', 'seal.bus')->setPublic(true);
        if ($this->withActionLog && ($this->sealing['enabled'] ?? true) === true) {
            $container->setAlias('test.seal_store', SealStore::class)->setPublic(true);
            foreach ([
                'sealer'      => DbalAuditSealer::class,
                'verifier'    => DbalAuditChainVerifier::class,
                'checkpoints' => DbalAuditCheckpointWriter::class,
                'redactor'    => DbalAuditRedactor::class,
                'reader'      => DbalAuditChainReader::class,
                'anchor'      => DbalAuditChainAnchor::class,
            ] as $name => $service) {
                $container->setAlias('test.seal.dbal.' . $name, $service)->setPublic(true);
            }
        }

        $container->register('clock', NativeClock::class);
        $container->setAlias(ClockInterface::class, 'clock');
        $container->register('security.token_storage', TokenStorage::class)->setPublic(true);
        $container->setAlias(TokenStorageInterface::class, 'security.token_storage');
    }
}
