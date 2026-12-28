<?php

declare(strict_types=1);

namespace Fib\OutboxBridge\Migration;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Migration\MigrationStep;

class Migration1798470000AddOutboxEventDedupeKey extends MigrationStep
{
    public function getCreationTimestamp(): int
    {
        return 1798470000;
    }

    public function update(Connection $connection): void
    {
        $columnExists = (int) $connection->fetchOne(<<<'SQL'
                SELECT COUNT(*)
                FROM information_schema.columns
                WHERE table_schema = DATABASE()
                  AND table_name = 'fib_outbox_event'
                  AND column_name = 'dedupe_key'
            SQL) > 0;

        if (!$columnExists) {
            $connection->executeStatement(<<<'SQL'
                    ALTER TABLE `fib_outbox_event`
                    ADD COLUMN `dedupe_key` VARCHAR(191) NULL AFTER `aggregate_id`
                SQL);
        }

        $indexExists = (int) $connection->fetchOne(<<<'SQL'
                SELECT COUNT(*)
                FROM information_schema.statistics
                WHERE table_schema = DATABASE()
                  AND table_name = 'fib_outbox_event'
                  AND index_name = 'uniq.fib_outbox_event.dedupe_key'
            SQL) > 0;

        if (!$indexExists) {
            $connection->executeStatement(<<<'SQL'
                    CREATE UNIQUE INDEX `uniq.fib_outbox_event.dedupe_key`
                    ON `fib_outbox_event` (`dedupe_key`)
                SQL);
        }
    }

    public function updateDestructive(Connection $connection): void
    {
    }
}
