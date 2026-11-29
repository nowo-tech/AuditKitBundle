<?php

declare(strict_types=1);

namespace Nowo\AuditKitBundle\Tests\Integration\Seal;

use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Connection as DriverConnection;
use Doctrine\DBAL\Driver\Middleware;
use Doctrine\DBAL\Driver\Middleware\AbstractConnectionMiddleware;
use Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware;
use Doctrine\DBAL\Driver\Statement;

/** DBAL middleware that applies the {@see SealFaults} a test armed. */
final readonly class FailingSealWrites implements Middleware
{
    public function __construct(private SealFaults $faults)
    {
    }

    public function wrap(Driver $driver): Driver
    {
        return new class($driver, $this->faults) extends AbstractDriverMiddleware {
            public function __construct(Driver $driver, private readonly SealFaults $faults)
            {
                parent::__construct($driver);
            }

            public function connect(array $params): DriverConnection
            {
                return new class(parent::connect($params), $this->faults) extends AbstractConnectionMiddleware {
                    public function __construct(DriverConnection $connection, private readonly SealFaults $faults)
                    {
                        parent::__construct($connection);
                    }

                    public function prepare(string $sql): Statement
                    {
                        if ($this->faults->disturb($sql)) {
                            parent::exec(SealFaults::CONCURRENT_ROW);
                        }

                        return parent::prepare($sql);
                    }
                };
            }
        };
    }
}
