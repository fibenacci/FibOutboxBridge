<?php

declare(strict_types=1);

namespace Fib\OutboxBridge\Migration;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Migration\MigrationStep;

class Migration1798490000AddOutboxDeliveryResult extends MigrationStep
{
    private const COLUMNS = [
        'http_status' => 'SMALLINT UNSIGNED NULL',
        'remote_id'   => 'VARCHAR(191) NULL',
        'details'     => 'JSON NULL',
    ];

    public function getCreationTimestamp(): int
    {
        return 1798490000;
    }

    public function update(Connection $connection): void
    {
        $existing = $connection->fetchFirstColumn(<<<'SQL'
                SELECT column_name
                FROM information_schema.columns
                WHERE table_schema = DATABASE()
                  AND table_name = 'fib_outbox_delivery'
            SQL);

        foreach (self::COLUMNS as $column => $definition) {
            if (\in_array($column, $existing, true)) {
                continue;
            }

            $connection->executeStatement(sprintf(
                'ALTER TABLE `fib_outbox_delivery` ADD COLUMN `%s` %s',
                $column,
                $definition,
            ));
        }
    }

    public function updateDestructive(Connection $connection): void
    {
    }
}
