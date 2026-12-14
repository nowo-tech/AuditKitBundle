<?php

declare(strict_types=1);

namespace Nowo\AuditKitBundle\Tests\Support;

use Nowo\AuditKitBundle\Settings\AuditKitConfig;
use Nowo\AuditKitBundle\Settings\AuditKitConfigProviderInterface;

/** Port that a test changes between calls, like a database value saved by an admin. */
final class MutableConfigProvider implements AuditKitConfigProviderInterface
{
    public int $calls = 0;

    public function __construct(public AuditKitConfig $config = new AuditKitConfig())
    {
    }

    public function current(): AuditKitConfig
    {
        ++$this->calls;

        return $this->config;
    }
}
