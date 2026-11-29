<?php

declare(strict_types=1);

namespace Nowo\AuditKitBundle\Tests\Unit\Seal;

use LogicException;
use Nowo\AuditKitBundle\Seal\SealActivation;
use Nowo\AuditKitBundle\Seal\SealNotReadyException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Symfony\Component\Messenger\Exception\UnrecoverableExceptionInterface;

final class SealActivationTest extends TestCase
{
    /**
     * @return iterable<string, array{bool|int|string, bool}>
     */
    public static function values(): iterable
    {
        yield 'true' => [true, true];
        yield 'false' => [false, false];
        yield 'string 1' => ['1', true];
        yield 'string 0' => ['0', false];
        yield 'string off' => ['off', false];
        yield 'string yes' => ['yes', true];
        yield 'empty string' => ['', false];
        yield 'int 1' => [1, true];
        yield 'int 0' => [0, false];
    }

    #[DataProvider('values')]
    public function testActive(bool|int|string $value, bool $active): void
    {
        self::assertSame($active, (new SealActivation($value))->active());
    }

    public function testDefaultsToActive(): void
    {
        self::assertTrue((new SealActivation())->active());
    }

    public function testAValueThatIsNotABooleanFails(): void
    {
        $this->expectException(SealNotReadyException::class);
        $this->expectExceptionMessage('got "maybe"');
        (new SealActivation('maybe'))->active();
    }

    public function testNullFails(): void
    {
        $this->expectException(SealNotReadyException::class);
        $this->expectExceptionMessage('got null');
        (new SealActivation(null))->active();
    }

    public function testUnsignedIsAllowedWhenSignedInDebugOrAccepted(): void
    {
        (new SealActivation(true, true))->assertSigned();
        (new SealActivation(true, false, true))->assertSigned();
        (new SealActivation(true, false, false, true))->assertSigned();
        $this->expectNotToPerformAssertions();
    }

    public function testUnsignedFailsInProduction(): void
    {
        $this->expectException(SealNotReadyException::class);
        $this->expectExceptionMessage('sealing.signing.allow_unsigned: true');
        (new SealActivation(true))->assertSigned();
    }

    /** ZES-AK-L3: a misconfiguration is not retried by Messenger. */
    public function testNotReadyIsUnrecoverableForMessenger(): void
    {
        $class = new ReflectionClass(SealNotReadyException::class);

        self::assertTrue($class->implementsInterface(UnrecoverableExceptionInterface::class));
        self::assertTrue($class->isSubclassOf(LogicException::class));
    }
}
