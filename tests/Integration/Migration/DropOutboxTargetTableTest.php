<?php

declare(strict_types=1);

namespace Fib\OutboxBridge\Tests\Integration\Migration;

use Fib\OutboxBridge\Migration\Migration1798600000DropOutboxTargetTable;
use Fib\OutboxBridge\Tests\Integration\DatabaseTestCase;
use PHPUnit\Framework\Attributes\CoversClass;

#[CoversClass(Migration1798600000DropOutboxTargetTable::class)]
final class DropOutboxTargetTableTest extends DatabaseTestCase
{
    protected function tearDown(): void
    {
        $this->connection->executeStatement('DROP TABLE IF EXISTS `fib_outbox_target`');
    }

    public function testTargetsBecomeDestinationsBeforeTheTableGoes(): void
    {
        $this->createTargetTable();
        $this->addTarget('crm', 'CRM');

        (new Migration1798600000DropOutboxTargetTable())->update($this->connection);

        self::assertSame(
            ['name' => 'CRM', 'type' => 'webhook', 'is_active' => '1', 'config' => '{"url": "https://crm.test"}'],
            $this->fetchDestination('crm'),
        );
        self::assertFalse($this->targetTableExists());
    }

    public function testAnExistingDestinationWins(): void
    {
        $this->addDestination('erp');
        $before = $this->fetchDestination('erp');
        $this->createTargetTable();
        $this->addTarget('erp', 'Old ERP');

        (new Migration1798600000DropOutboxTargetTable())->update($this->connection);

        self::assertSame($before, $this->fetchDestination('erp'));
        self::assertFalse($this->targetTableExists());
    }

    public function testRunningWithoutTheTableIsHarmless(): void
    {
        $migration = new Migration1798600000DropOutboxTargetTable();

        $migration->update($this->connection);
        $migration->update($this->connection);

        self::assertFalse($this->targetTableExists());
    }

    private function createTargetTable(): void
    {
        $this->connection->executeStatement(<<<'SQL'
            CREATE TABLE `fib_outbox_target` (
                `id` CHAR(32) NOT NULL,
                `name` VARCHAR(191) NOT NULL,
                `technical_name` VARCHAR(100) NOT NULL,
                `type` VARCHAR(32) NOT NULL,
                `is_active` TINYINT(1) NOT NULL DEFAULT 1,
                `config` JSON NULL,
                `created_at` DATETIME(3) NOT NULL,
                `updated_at` DATETIME(3) NULL,
                PRIMARY KEY (`id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
    }

    private function addTarget(string $technicalName, string $name): void
    {
        $this->connection->insert('fib_outbox_target', [
            'id'             => md5('target-' . $technicalName),
            'name'           => $name,
            'technical_name' => $technicalName,
            'type'           => 'webhook',
            'is_active'      => 1,
            'config'         => '{"url": "https://crm.test"}',
            'created_at'     => '2026-01-01 00:00:00.000',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function fetchDestination(string $technicalName): array
    {
        $row = $this->connection->fetchAssociative(
            'SELECT `name`, `type`, `is_active`, `config` FROM `fib_outbox_destination` WHERE `technical_name` = :name',
            ['name' => $technicalName],
        );
        self::assertIsArray($row);

        return array_map(static fn (mixed $value): string => (string) $value, $row);
    }

    private function targetTableExists(): bool
    {
        return (bool) $this->connection->fetchOne(<<<'SQL'
            SELECT COUNT(*)
            FROM information_schema.tables
            WHERE table_schema = DATABASE()
              AND table_name = 'fib_outbox_target'
            SQL);
    }
}
