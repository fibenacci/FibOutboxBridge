<?php

declare(strict_types=1);

namespace Fib\OutboxBridge\Migration;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Migration\MigrationStep;

/**
 * Routes are gone: the Flow Builder decides which event goes to which destination, and code names its
 * destinations itself.
 */
class Migration1798500000DropOutboxRouteTable extends MigrationStep
{
    public function getCreationTimestamp(): int
    {
        return 1798500000;
    }

    public function update(Connection $connection): void
    {
        $connection->executeStatement('DROP TABLE IF EXISTS `fib_outbox_route`');
    }

    public function updateDestructive(Connection $connection): void
    {
    }
}
