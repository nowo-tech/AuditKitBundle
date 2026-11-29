<?php

declare(strict_types=1);

namespace Nowo\AuditKitBundle\Tests\Integration\Seal;

use Nowo\AuditKitBundle\Seal\Messenger\SealAuditChainHandler;
use Nowo\AuditKitBundle\Seal\Messenger\SealAuditChainMessage;
use Nowo\AuditKitBundle\Seal\Messenger\VerifyAuditChainHandler;
use Nowo\AuditKitBundle\Seal\Messenger\VerifyAuditChainMessage;
use Nowo\AuditKitBundle\Seal\SealActivation;
use Nowo\AuditKitBundle\Seal\SealNotReadyException;
use Nowo\AuditKitBundle\Seal\SealRunResult;
use Nowo\AuditKitBundle\Seal\VerificationResult;
use ReflectionClass;
use RuntimeException;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\EventListener\SendFailedMessageForRetryListener;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Retry\MultiplierRetryStrategy;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Throwable;

/**
 * REQ-MSG-001: the sealing messages and their failure policy. Handlers succeed through the bus; a misconfigured chain
 * fails with {@see SealNotReadyException}, which Messenger does not retry; a transient failure is retried.
 */
final class SealMessengerTest extends SealKernelTestCase
{
    public function testHandlersRunThroughTheBus(): void
    {
        $this->boot();
        $this->log(2, $this->user('alice'));

        $sealed = $this->bus()->dispatch(new SealAuditChainMessage())->last(HandledStamp::class)?->getResult();
        self::assertInstanceOf(SealRunResult::class, $sealed);
        self::assertSame(2, $sealed->sealed);
        $verified = $this->bus()->dispatch(new VerifyAuditChainMessage(1))->last(HandledStamp::class)?->getResult();
        self::assertInstanceOf(VerificationResult::class, $verified);
        self::assertTrue($verified->ok);
        self::assertSame(2, $verified->rowsChecked);

        // Redelivery is safe: a second run seals nothing more and verifies the same chain.
        $again = $this->bus()->dispatch(new SealAuditChainMessage())->last(HandledStamp::class)?->getResult();
        self::assertInstanceOf(SealRunResult::class, $again);
        self::assertSame(0, $again->sealed);
    }

    public function testAMisconfiguredChainFailsTheMessageWithoutARetry(): void
    {
        $this->boot(['signing' => ['allow_unsigned' => false]]);
        $this->log(1, $this->user('alice'));

        foreach ([new SealAuditChainMessage(), new VerifyAuditChainMessage(1)] as $message) {
            try {
                $this->bus()->dispatch($message);
                self::fail('HandlerFailedException expected');
            } catch (HandlerFailedException $failed) {
                $wrapped = $failed->getWrappedExceptions();
                self::assertCount(1, $wrapped);
                $cause = reset($wrapped);
                self::assertInstanceOf(SealNotReadyException::class, $cause);
                self::assertSame(SealActivation::UNSIGNED_IN_PRODUCTION, $cause->getMessage());
                self::assertFalse($this->retried($message, $failed), 'A misconfiguration is not retried.');
            }
        }
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM nowo_audit_seal'));
    }

    public function testATransientFailureIsRetried(): void
    {
        self::assertTrue($this->retried(new SealAuditChainMessage(), new RuntimeException('database gone away')));
    }

    public function testHandlersCarryTheMessengerAttribute(): void
    {
        foreach ([SealAuditChainHandler::class, VerifyAuditChainHandler::class] as $handler) {
            self::assertCount(1, (new ReflectionClass($handler))->getAttributes(AsMessageHandler::class));
        }
    }

    /** Runs Messenger's retry listener on a failure received from an async transport; true when it is retried. */
    private function retried(object $message, Throwable $failure): bool
    {
        $transport = new InMemoryTransport();
        $senders   = new Container();
        $senders->set('async', $transport);
        $strategies = new Container();
        $strategies->set('async', new MultiplierRetryStrategy(3, 0));

        $envelope = new Envelope($message, [new ReceivedStamp('async')]);
        $event    = new WorkerMessageFailedEvent($envelope, 'async', $failure instanceof HandlerFailedException ? new HandlerFailedException($envelope, $failure->getWrappedExceptions()) : $failure);
        (new SendFailedMessageForRetryListener($senders, $strategies))->onMessageFailed($event);

        return $event->willRetry() && $transport->getSent() !== [];
    }

    private function bus(): MessageBusInterface
    {
        $bus = $this->kernel->getContainer()->get('test.seal.bus');
        self::assertInstanceOf(MessageBusInterface::class, $bus);

        return $bus;
    }
}
