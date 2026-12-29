<?php

declare(strict_types=1);

namespace Fib\OutboxBridge\Tests\Integration\Core\Outbox\Service;

use Fib\OutboxBridge\Core\Flow\Service\OutboxDestinationSelector;
use Fib\OutboxBridge\Core\Outbox\Domain\DomainEvent;
use Fib\OutboxBridge\Core\Outbox\Exception\UnknownDestinationException;
use Fib\OutboxBridge\Core\Outbox\Repository\OutboxRepository;
use Fib\OutboxBridge\Core\Outbox\Service\Outbox;
use Fib\OutboxBridge\Tests\Integration\DatabaseTestCase;
use PHPUnit\Framework\Attributes\CoversClass;

#[CoversClass(Outbox::class)]
final class OutboxTest extends DatabaseTestCase
{
    private Outbox $outbox;

    protected function setUp(): void
    {
        parent::setUp();

        $this->outbox = new Outbox($this->repository, new OutboxDestinationSelector($this->connection));
    }

    public function testEventIsStoredWithOnePendingDeliveryPerNamedDestination(): void
    {
        $this->addDestination('erp');
        $this->addDestination('crm');
        $this->addDestination('bi');
        $event = $this->createEvent();

        self::assertTrue($this->outbox->enqueue($event, 'erp', 'crm'));

        self::assertSame(OutboxRepository::STATUS_PENDING, $this->fetchDelivery($event->getId(), 'erp')['status']);
        self::assertSame(OutboxRepository::STATUS_PENDING, $this->fetchDelivery($event->getId(), 'crm')['status']);
        self::assertSame(2, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM `fib_outbox_delivery`'));
        self::assertCount(2, $this->repository->claimDeliveryBatch(10, 'worker-a', 60));
    }

    public function testADestinationNamedTwiceGetsOneDelivery(): void
    {
        $this->addDestination('erp');

        $this->outbox->enqueue($this->createEvent(), 'erp', 'erp');

        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM `fib_outbox_delivery`'));
    }

    public function testUnknownDestinationIsRejectedNamingItAndNothingIsStored(): void
    {
        $this->addDestination('erp');

        try {
            $this->outbox->enqueue($this->createEvent(), 'erp', 'carrier-pigeon');
            self::fail('An unknown destination must be rejected.');
        } catch (UnknownDestinationException $exception) {
            self::assertStringContainsString('carrier-pigeon', $exception->getMessage());
        }

        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM `fib_outbox_event`'));
    }

    public function testInactiveDestinationIsRejected(): void
    {
        $this->addDestination('erp', isActive: false);

        $this->expectException(UnknownDestinationException::class);

        $this->outbox->enqueue($this->createEvent(), 'erp');
    }

    public function testEnqueueWithoutADestinationIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->outbox->enqueue($this->createEvent());
    }

    public function testSecondEventWithTheSameDedupeKeyStoresNothing(): void
    {
        $this->addDestination('google_ads');

        self::assertTrue($this->outbox->enqueue($this->createEvent('paid:order-1'), 'google_ads'));
        self::assertFalse($this->outbox->enqueue($this->createEvent('paid:order-1'), 'google_ads'));

        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM `fib_outbox_event`'));
    }

    private function createEvent(?string $dedupeKey = null): DomainEvent
    {
        return DomainEvent::create('checkout.order.paid', 'order', 'order-1', ['orderId' => 'order-1'], dedupeKey: $dedupeKey);
    }
}
