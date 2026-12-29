<?php

declare(strict_types=1);

namespace Fib\OutboxBridge\Migration;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Migration\MigrationStep;

/**
 * Targets were the predecessor of destinations. Rows that never made it across are copied before the
 * table goes; a destination with the same id or technical name wins.
 */
class Migration1798600000DropOutboxTargetTable extends MigrationStep
{
    public function getCreationTimestamp(): int
    {
        return 1798600000;
    }

    public function update(Connection $connection): void
    {
        $targetTableExists = (int) $connection->fetchOne(<<<'SQL'
            SELECT COUNT(*)
            FROM information_schema.tables
            WHERE table_schema = DATABASE()
              AND table_name = 'fib_outbox_target'
            SQL) > 0;

        if (!$targetTableExists) {
            return;
        }

        $connection->executeStatement(<<<'SQL'
            INSERT IGNORE INTO `fib_outbox_destination`
                (`id`, `name`, `technical_name`, `type`, `is_active`, `config`, `created_at`, `updated_at`)
            SELECT `id`, `name`, `technical_name`, `type`, `is_active`, `config`, `created_at`, `updated_at`
            FROM `fib_outbox_target`
            SQL);

        $connection->executeStatement('DROP TABLE `fib_outbox_target`');
    }

    public function updateDestructive(Connection $connection): void
    {
    }
}
