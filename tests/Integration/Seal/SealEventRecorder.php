<?php

declare(strict_types=1);

namespace Nowo\AuditKitBundle\Tests\Integration\Seal;

/** Collects the chain events the kernel dispatches. */
final class SealEventRecorder
{
    /** @var list<object> */
    public array $events = [];

    public function record(object $event): void
    {
        $this->events[] = $event;
    }
}
