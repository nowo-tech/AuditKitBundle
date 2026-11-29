<?php

declare(strict_types=1);

namespace Nowo\AuditKitBundle\Tests\Integration\Seal;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use InvalidArgumentException;
use Nowo\AuditKitBundle\ActionLog\Command\PurgeActionLogCommand;
use Nowo\AuditKitBundle\Seal\AuditChainAnchorInterface;
use Nowo\AuditKitBundle\Seal\Command\SealAuditChainCommand;
use Nowo\AuditKitBundle\Seal\NullAuditChain;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\Filesystem\Filesystem;

/** `nowo_audit_kit.sealing` wiring: no-op ports while disabled, validation, signing service. */
final class SealConfigurationTest extends TestCase
{
    private ?SealTestKernel $kernel = null;

    protected function setUp(): void
    {
        (new Filesystem())->remove(sys_get_temp_dir() . '/nowo-audit-kit-seal-kernel');
    }

    protected function tearDown(): void
    {
        $this->kernel?->shutdown();
    }

    public function testDisabledPortsResolveToTheNoOpChain(): void
    {
        $container = $this->boot(['enabled' => false]);

        foreach (['sealer', 'verifier', 'checkpoints', 'redactor', 'reader', 'anchor'] as $name) {
            self::assertInstanceOf(NullAuditChain::class, $container->get('test.seal.' . $name));
        }

        self::assertNotNull($this->kernel);
        $application = new Application($this->kernel);
        self::assertFalse($application->has(SealAuditChainCommand::NAME));

        // The purge still deletes through the no-op checkpoint writer.
        $em = $container->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        (new SchemaTool($em))->createSchema($em->getMetadataFactory()->getAllMetadata());
        $em->getConnection()->executeStatement("INSERT INTO kernel_action_log (action, context, created_at) VALUES ('page.viewed', '[]', '2000-01-01 00:00:00')");
        $tester = new CommandTester($application->find(PurgeActionLogCommand::NAME));
        self::assertSame(0, $tester->execute(['--action' => ['page.viewed']]));
        self::assertSame(0, (int) $em->getConnection()->fetchOne('SELECT COUNT(*) FROM kernel_action_log'));
        self::assertNotContains('nowo_audit_seal', $em->getConnection()->createSchemaManager()->listTableNames(), implode(',', $em->getConnection()->createSchemaManager()->listTableNames()));
    }

    public function testDisabledWithoutActionLog(): void
    {
        $container = $this->boot(['enabled' => false], false);

        self::assertInstanceOf(NullAuditChain::class, $container->get('test.seal.reader'));
    }

    public function testEnabledNeedsTheActionLog(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('needs the action log');
        $this->boot([], false);
    }

    public function testSigningNeedsAKey(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('signing.key');
        $this->boot(['signing' => ['algorithm' => 'hmac-sha256']]);
    }

    public function testTablePrefixIsValidated(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->boot(['table_prefix' => 'Bad-Prefix']);
    }

    public function testSigningService(): void
    {
        $container = $this->boot(['signing' => ['service' => 'test.seal_key_provider']]);
        $em        = $container->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        (new SchemaTool($em))->createSchema($em->getMetadataFactory()->getAllMetadata());

        $anchor = $container->get('test.seal.anchor');
        self::assertInstanceOf(AuditChainAnchorInterface::class, $anchor);
        self::assertSame('svc', $anchor->anchor()->keyId);
    }

    /**
     * @param array<string, mixed> $sealing
     */
    private function boot(array $sealing, bool $withActionLog = true): ContainerInterface
    {
        $this->kernel = new SealTestKernel($sealing, $withActionLog);
        $this->kernel->boot();

        return $this->kernel->getContainer();
    }
}
