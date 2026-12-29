<?php

declare(strict_types=1);

namespace Fib\OutboxBridge\Tests\Integration;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;
use Fib\OutboxBridge\Core\Outbox\Domain\DomainEvent;
use Fib\OutboxBridge\Core\Outbox\Repository\OutboxRepository;
use Fib\OutboxBridge\Migration\Migration1769020000CreateOutboxTable;
use Fib\OutboxBridge\Migration\Migration1769021000CreateOutboxDeliveryTable;
use Fib\OutboxBridge\Migration\Migration1769022000CreateOutboxRoutingTables;
use Fib\OutboxBridge\Migration\Migration1769023000CreateOutboxDestinationAndDeliveryReference;
use Fib\OutboxBridge\Migration\Migration1798470000AddOutboxEventDedupeKey;
use Fib\OutboxBridge\Migration\Migration1798490000AddOutboxDeliveryResult;
use Fib\OutboxBridge\Migration\Migration1798500000DropOutboxRouteTable;
use Fib\OutboxBridge\Migration\Migration1798600000DropOutboxTargetTable;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Defaults;

/**
 * Runs the plugin's migrations against the database in DATABASE_URL and empties its tables before each test.
 */
abstract class DatabaseTestCase extends TestCase
{
    private const TABLES = [
        'fib_outbox_delivery',
        'fib_outbox_event',
        'fib_outbox_destination',
    ];

    protected Connection $connection;

    protected OutboxRepository $repository;

    private static ?Connection $sharedConnection = null;

    protected function setUp(): void
    {
        $this->connection = self::sharedConnection();

        foreach (self::TABLES as $table) {
            $this->connection->executeStatement(sprintf('DELETE FROM `%s`', $table));
        }

        $this->repository = new OutboxRepository($this->connection);
    }

    /**
     * @param list<string> $targetKeys
     */
    protected function appendEvent(array $targetKeys = ['erp'], string $type = 'recording', ?string $dedupeKey = null): DomainEvent
    {
        $event = DomainEvent::create('checkout.order.placed', 'order', 'order-1', ['orderId' => 'order-1'], dedupeKey: $dedupeKey);

        $destinations = [];

        foreach ($targetKeys as $targetKey) {
            $destinations[] = ['id' => md5($targetKey), 'key' => $targetKey, 'type' => $type, 'config' => ['url' => 'https://example.test']];
        }

        $this->repository->appendWithDestinations($event, $destinations);

        return $event;
    }

    protected function addDestination(string $technicalName, bool $isActive = true, string $type = 'recording'): void
    {
        $this->connection->insert('fib_outbox_destination', [
            'id'             => md5($technicalName),
            'name'           => $technicalName,
            'technical_name' => $technicalName,
            'type'           => $type,
            'is_active'      => (int) $isActive,
            'config'         => '{"url":"https://example.test"}',
            'created_at'     => self::storageTime('now'),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    protected function fetchDelivery(string $eventId, string $targetKey = 'erp'): array
    {
        $row = $this->connection->fetchAssociative(
            'SELECT * FROM `fib_outbox_delivery` WHERE `event_id` = :eventId AND `target_key` = :targetKey',
            ['eventId' => $eventId, 'targetKey' => $targetKey],
        );

        self::assertIsArray($row, sprintf('No delivery for event %s and target %s.', $eventId, $targetKey));

        return $row;
    }

    /**
     * @return array<string, mixed>
     */
    protected function fetchEvent(string $eventId): array
    {
        $row = $this->connection->fetchAssociative('SELECT * FROM `fib_outbox_event` WHERE `id` = :id', ['id' => $eventId]);

        self::assertIsArray($row, sprintf('No event %s.', $eventId));

        return $row;
    }

    /**
     * @param array<string, mixed> $values
     */
    protected function updateDelivery(string $eventId, array $values, string $targetKey = 'erp'): void
    {
        $this->connection->update('fib_outbox_delivery', $values, ['event_id' => $eventId, 'target_key' => $targetKey]);
    }

    protected static function storageTime(string $modifier): string
    {
        return (new \DateTimeImmutable())->modify($modifier)->format(Defaults::STORAGE_DATE_TIME_FORMAT);
    }

    /**
     * Makes the next test run the migrations again, for a test that dropped the tables.
     */
    protected static function forgetSchema(): void
    {
        self::$sharedConnection = null;
    }

    private static function sharedConnection(): Connection
    {
        if (self::$sharedConnection !== null) {
            return self::$sharedConnection;
        }

        $url = getenv('DATABASE_URL');

        if ($url === false || $url === '') {
            self::fail('DATABASE_URL is not set; run the integration suite with `make test-integration`.');
        }

        $connection = DriverManager::getConnection((new DsnParser(['mysql' => 'pdo_mysql']))->parse($url));

        (new Migration1769020000CreateOutboxTable())->update($connection);
        (new Migration1769021000CreateOutboxDeliveryTable())->update($connection);
        (new Migration1769022000CreateOutboxRoutingTables())->update($connection);
        (new Migration1769023000CreateOutboxDestinationAndDeliveryReference())->update($connection);
        (new Migration1798470000AddOutboxEventDedupeKey())->update($connection);
        (new Migration1798490000AddOutboxDeliveryResult())->update($connection);
        (new Migration1798500000DropOutboxRouteTable())->update($connection);
        (new Migration1798600000DropOutboxTargetTable())->update($connection);

        return self::$sharedConnection = $connection;
    }
}
