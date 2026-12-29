<?php

declare(strict_types=1);

namespace Fib\OutboxBridge\Tests\Integration\Core\Outbox\Repository;

use Fib\OutboxBridge\Core\Outbox\Destination\DeliveryResult;
use Fib\OutboxBridge\Core\Outbox\Domain\DomainEvent;
use Fib\OutboxBridge\Core\Outbox\Repository\OutboxRepository;
use Fib\OutboxBridge\Tests\Integration\DatabaseTestCase;
use PHPUnit\Framework\Attributes\CoversClass;

#[CoversClass(OutboxRepository::class)]
final class OutboxRepositoryTest extends DatabaseTestCase
{
    public function testAppendedEventGetsOnePendingDeliveryPerDestination(): void
    {
        $event = $this->appendEvent(['erp', 'crm']);

        $stored = $this->fetchEvent($event->getId());
        self::assertSame('checkout.order.placed', $stored['event_name']);
        self::assertSame(OutboxRepository::STATUS_PENDING, $stored['status']);
        self::assertSame(['orderId' => 'order-1'], json_decode((string) $stored['payload'], true));

        foreach (['erp', 'crm'] as $targetKey) {
            $delivery = $this->fetchDelivery($event->getId(), $targetKey);
            self::assertSame(OutboxRepository::STATUS_PENDING, $delivery['status']);
            self::assertSame(md5($targetKey), $delivery['destination_id']);
            self::assertSame(0, (int) $delivery['attempts']);
        }
    }

    public function testEventWithoutDestinationsIsNotStored(): void
    {
        $this->appendEvent([]);

        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM `fib_outbox_event`'));
    }

    public function testEventWithAKnownDedupeKeyIsStoredOnce(): void
    {
        $first = $this->appendEvent(dedupeKey: 'google_ads.paid_order:order-1');

        $duplicate = DomainEvent::create('checkout.order.placed', 'order', 'order-1', ['orderId' => 'order-1'], dedupeKey: 'google_ads.paid_order:order-1');
        $stored    = $this->repository->appendWithDestinations($duplicate, [['id' => md5('crm'), 'key' => 'crm', 'type' => 'recording', 'config' => []]]);

        self::assertFalse($stored);
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM `fib_outbox_event`'));
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM `fib_outbox_delivery`'));
        self::assertSame('google_ads.paid_order:order-1', $this->fetchEvent($first->getId())['dedupe_key']);
    }

    public function testEventsWithDifferentOrNoDedupeKeysAreAllStored(): void
    {
        $this->appendEvent(dedupeKey: 'google_ads.paid_order:order-1');
        $this->appendEvent(dedupeKey: 'google_ads.paid_order:order-2');
        $this->appendEvent();
        $this->appendEvent();

        self::assertSame(4, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM `fib_outbox_event`'));
    }

    public function testStoringAnEventReportsWhetherItWasStored(): void
    {
        $event = DomainEvent::create('checkout.order.placed', 'order', 'order-1', []);

        self::assertFalse($this->repository->appendWithDestinations($event, []));
        self::assertTrue($this->repository->appendWithDestinations($event, [['id' => md5('erp'), 'key' => 'erp', 'type' => 'recording', 'config' => []]]));
    }

    public function testRouteBasedAppendStoresNothingForAnEventNoRouteMatches(): void
    {
        $this->addRoute('checkout.order.*');

        $stored = $this->repository->appendMany([
            DomainEvent::create('product.stock.changed', 'product', 'p-1', []),
            DomainEvent::create('checkout.order.placed', 'order', 'o-1', []),
        ]);

        self::assertSame(1, $stored);
        self::assertSame(['checkout.order.placed'], $this->connection->fetchFirstColumn('SELECT `event_name` FROM `fib_outbox_event`'));
        self::assertSame(0, $this->repository->getStatusCounts()[OutboxRepository::STATUS_PUBLISHED]);
    }

    public function testAppendReportsWhetherARouteTookTheEvent(): void
    {
        $this->addRoute('checkout.order.*');

        self::assertFalse($this->repository->append(DomainEvent::create('product.stock.changed', 'product', 'p-1', [])));
        self::assertTrue($this->repository->append(DomainEvent::create('checkout.order.placed', 'order', 'o-1', [])));
    }

    public function testAnUnroutedEventDoesNotUseUpItsDedupeKey(): void
    {
        self::assertFalse($this->repository->append(DomainEvent::create('checkout.order.paid', 'order', 'o-1', [], dedupeKey: 'paid:o-1')));

        $this->addRoute('checkout.order.*');

        self::assertTrue($this->repository->append(DomainEvent::create('checkout.order.paid', 'order', 'o-1', [], dedupeKey: 'paid:o-1')));
    }

    public function testEventIsDeadOnceADeliveryIsDeadAndNoneIsStillDue(): void
    {
        $event   = $this->appendEvent(['erp', 'crm']);
        $claimed = $this->repository->claimDeliveryBatch(10, 'worker-a', 60);
        $rows    = array_column($claimed, 'delivery_id', 'target_key');
        $owner   = (string) $claimed[0]['delivery_lock_owner'];

        $this->repository->markDeliveryPublished((string) $rows['erp'], $event->getId(), $owner);
        $this->repository->markDeliveryDead((string) $rows['crm'], $event->getId(), $owner, 3, 'HTTP 400');

        self::assertSame(OutboxRepository::STATUS_DEAD, $this->fetchEvent($event->getId())['status']);
        self::assertSame(1, $this->repository->getStatusCounts()[OutboxRepository::STATUS_DEAD]);
    }

    public function testLagOfTheOldestPendingEventIgnoresTheDatabaseTimeZone(): void
    {
        $this->appendEvent();
        $this->connection->executeStatement("SET time_zone = '+05:00'");

        try {
            $lag = $this->repository->getOldestPendingLagSeconds();
        } finally {
            $this->connection->executeStatement("SET time_zone = '+00:00'");
        }

        self::assertNotNull($lag);
        self::assertLessThan(60, $lag);
    }

    public function testRouteBasedAppendSkipsAnEventWithAKnownDedupeKey(): void
    {
        $this->addRoute('product.stock.*');

        $stored = $this->repository->appendMany([
            DomainEvent::create('product.stock.changed', 'product', 'p-1', [], dedupeKey: 'stock:p-1:42'),
            DomainEvent::create('product.stock.changed', 'product', 'p-1', [], dedupeKey: 'stock:p-1:42'),
            DomainEvent::create('product.stock.changed', 'product', 'p-2', [], dedupeKey: 'stock:p-2:7'),
        ]);

        self::assertSame(2, $stored);
        self::assertSame(2, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM `fib_outbox_event`'));
    }

    public function testEventIsNotStoredWhenOneOfItsDeliveriesCannotBeStored(): void
    {
        $event = DomainEvent::create('checkout.order.placed', 'order', 'order-1', [], dedupeKey: 'order-1');

        try {
            $this->repository->appendWithDestinations($event, [
                ['id' => md5('erp'), 'key' => 'erp', 'type' => 'recording', 'config' => []],
                ['id' => md5('long'), 'key' => str_repeat('k', 101), 'type' => 'recording', 'config' => []],
            ]);
            self::fail('A target key longer than the column was stored.');
        } catch (\Doctrine\DBAL\Exception) {
        }

        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM `fib_outbox_event`'));
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM `fib_outbox_delivery`'));
        self::assertTrue($this->repository->appendWithDestinations($event, [['id' => md5('erp'), 'key' => 'erp', 'type' => 'recording', 'config' => []]]));
    }

    public function testDuplicateEventIdWithoutADedupeKeyIsStillAnError(): void
    {
        $event = $this->appendEvent();

        $this->expectException(\Doctrine\DBAL\Exception\UniqueConstraintViolationException::class);

        $this->repository->appendWithDestinations($event, [['id' => md5('erp'), 'key' => 'erp', 'type' => 'recording', 'config' => []]]);
    }

    public function testClaimLocksADueDeliveryAndReturnsItWithItsEvent(): void
    {
        $event = $this->appendEvent();

        $rows = $this->repository->claimDeliveryBatch(10, 'worker-a', 60);

        self::assertCount(1, $rows);
        self::assertSame($event->getId(), $rows[0]['event_id']);
        self::assertSame('erp', $rows[0]['target_key']);
        self::assertSame('recording', $rows[0]['target_type']);
        self::assertSame('checkout.order.placed', $rows[0]['event_name']);

        $delivery = $this->fetchDelivery($event->getId());
        self::assertSame(OutboxRepository::STATUS_PROCESSING, $delivery['status']);
        self::assertStringStartsWith('worker-a:', (string) $delivery['lock_owner']);
        self::assertGreaterThan(self::storageTime('+50 seconds'), $delivery['locked_until']);
    }

    public function testClaimMarksTheEventAsProcessing(): void
    {
        $event = $this->appendEvent();

        $rows = $this->repository->claimDeliveryBatch(10, 'worker-a', 60);

        self::assertSame(OutboxRepository::STATUS_PROCESSING, $this->fetchEvent($event->getId())['status']);
        self::assertSame(OutboxRepository::STATUS_PROCESSING, $rows[0]['status']);
    }

    public function testExpiredLockIsReleasedAsAFailedAttemptThatIsDueAtOnce(): void
    {
        $event = $this->appendEvent(['erp', 'crm']);
        $this->repository->claimDeliveryBatch(10, 'worker-a', 60);
        $this->updateDelivery($event->getId(), ['locked_until' => self::storageTime('-1 second')]);

        $released = $this->repository->releaseExpiredLocks(5);

        self::assertSame(1, $released['released']);
        self::assertSame([], $released['dead']);

        $expired = $this->fetchDelivery($event->getId());
        self::assertSame(OutboxRepository::STATUS_FAILED, $expired['status']);
        self::assertSame(1, (int) $expired['attempts']);
        self::assertNull($expired['locked_until']);
        self::assertNull($expired['lock_owner']);
        self::assertStringContainsString('lock expired', (string) $expired['last_error']);

        $untouched = $this->fetchDelivery($event->getId(), 'crm');
        self::assertSame(OutboxRepository::STATUS_PROCESSING, $untouched['status']);
        self::assertSame(0, (int) $untouched['attempts']);

        self::assertSame(['erp'], array_column($this->repository->claimDeliveryBatch(10, 'worker-b', 60), 'target_key'));
    }

    public function testExpiredLockOnTheLastAttemptIsReleasedAsDead(): void
    {
        $event = $this->appendEvent();
        $this->updateDelivery($event->getId(), ['attempts' => 2]);
        $this->repository->claimDeliveryBatch(10, 'worker-a', 60);
        $this->updateDelivery($event->getId(), ['locked_until' => self::storageTime('-1 second')]);

        $released = $this->repository->releaseExpiredLocks(3);

        self::assertSame(1, $released['released']);
        self::assertCount(1, $released['dead']);
        self::assertSame($event->getId(), $released['dead'][0]['event_id']);
        self::assertSame(3, (int) $released['dead'][0]['delivery_attempts']);

        $delivery = $this->fetchDelivery($event->getId());
        self::assertSame(OutboxRepository::STATUS_DEAD, $delivery['status']);
        self::assertSame(3, (int) $delivery['attempts']);
        self::assertSame(OutboxRepository::STATUS_DEAD, $this->fetchEvent($event->getId())['status']);
    }

    public function testLockThatHasNotExpiredIsNotReleased(): void
    {
        $event = $this->appendEvent();
        $this->repository->claimDeliveryBatch(10, 'worker-a', 60);

        self::assertSame(0, $this->repository->releaseExpiredLocks(5)['released']);
        self::assertSame(OutboxRepository::STATUS_PROCESSING, $this->fetchDelivery($event->getId())['status']);
    }

    public function testClaimedDeliveryIsNotClaimedAgain(): void
    {
        $this->appendEvent();

        self::assertCount(1, $this->repository->claimDeliveryBatch(10, 'worker-a', 60));
        self::assertSame([], $this->repository->claimDeliveryBatch(10, 'worker-b', 60));
    }

    public function testDeliveryThatIsNotYetAvailableIsNotClaimed(): void
    {
        $event = $this->appendEvent();
        $this->updateDelivery($event->getId(), ['available_at' => self::storageTime('+10 minutes')]);

        self::assertSame([], $this->repository->claimDeliveryBatch(10, 'worker-a', 60));
    }

    public function testClaimRespectsTheLimitAndTakesTheOldestFirst(): void
    {
        $event = $this->appendEvent(['erp', 'crm', 'bi']);
        $this->updateDelivery($event->getId(), ['available_at' => self::storageTime('-3 minutes')], 'bi');
        $this->updateDelivery($event->getId(), ['available_at' => self::storageTime('-2 minutes')], 'crm');
        $this->updateDelivery($event->getId(), ['available_at' => self::storageTime('-1 minute')], 'erp');

        $rows = $this->repository->claimDeliveryBatch(2, 'worker-a', 60);

        self::assertSame(['bi', 'crm'], array_column($rows, 'target_key'));
        self::assertSame(OutboxRepository::STATUS_PENDING, $this->fetchDelivery($event->getId(), 'erp')['status']);
    }

    public function testPublishedDeliveryReleasesItsLockAndPublishesTheEvent(): void
    {
        $event = $this->appendEvent();
        $rows  = $this->repository->claimDeliveryBatch(10, 'worker-a', 60);

        $this->repository->markDeliveryPublished((string) $rows[0]['delivery_id'], $event->getId(), (string) $rows[0]['delivery_lock_owner']);

        $delivery = $this->fetchDelivery($event->getId());
        self::assertSame(OutboxRepository::STATUS_PUBLISHED, $delivery['status']);
        self::assertNotNull($delivery['published_at']);
        self::assertNull($delivery['locked_until']);
        self::assertNull($delivery['lock_owner']);

        $stored = $this->fetchEvent($event->getId());
        self::assertSame(OutboxRepository::STATUS_PUBLISHED, $stored['status']);
        self::assertNotNull($stored['published_at']);
    }

    public function testRescheduledDeliveryIsClaimableOnlyOnceItIsDueAgain(): void
    {
        $event = $this->appendEvent();
        $rows  = $this->repository->claimDeliveryBatch(10, 'worker-a', 60);

        $this->repository->rescheduleDelivery(
            (string) $rows[0]['delivery_id'],
            $event->getId(),
            (string) $rows[0]['delivery_lock_owner'],
            1,
            new \DateTimeImmutable('+5 minutes'),
            'HTTP 503',
        );

        $delivery = $this->fetchDelivery($event->getId());
        self::assertSame(OutboxRepository::STATUS_FAILED, $delivery['status']);
        self::assertSame(1, (int) $delivery['attempts']);
        self::assertSame('HTTP 503', $delivery['last_error']);
        self::assertNull($delivery['locked_until']);

        $stored = $this->fetchEvent($event->getId());
        self::assertSame(OutboxRepository::STATUS_FAILED, $stored['status']);
        self::assertSame('HTTP 503', $stored['last_error']);

        self::assertSame([], $this->repository->claimDeliveryBatch(10, 'worker-a', 60));

        $this->updateDelivery($event->getId(), ['available_at' => self::storageTime('-1 second')]);

        $reclaimed = $this->repository->claimDeliveryBatch(10, 'worker-a', 60);
        self::assertCount(1, $reclaimed);
        self::assertSame(1, (int) $reclaimed[0]['delivery_attempts']);
    }

    public function testDeadDeliveryIsNeverClaimedAndMarksTheEventDead(): void
    {
        $event = $this->appendEvent();
        $rows  = $this->repository->claimDeliveryBatch(10, 'worker-a', 60);

        $this->repository->markDeliveryDead((string) $rows[0]['delivery_id'], $event->getId(), (string) $rows[0]['delivery_lock_owner'], 3, 'HTTP 400');

        $delivery = $this->fetchDelivery($event->getId());
        self::assertSame(OutboxRepository::STATUS_DEAD, $delivery['status']);
        self::assertSame(3, (int) $delivery['attempts']);
        self::assertSame(OutboxRepository::STATUS_DEAD, $this->fetchEvent($event->getId())['status']);
        self::assertSame([], $this->repository->claimDeliveryBatch(10, 'worker-a', 60));
    }

    public function testEventStaysFailedWhileOneOfItsDeliveriesIsStillFailing(): void
    {
        $event   = $this->appendEvent(['erp', 'crm']);
        $claimed = $this->repository->claimDeliveryBatch(10, 'worker-a', 60);
        $rows    = array_column($claimed, 'delivery_id', 'target_key');
        $owner   = (string) $claimed[0]['delivery_lock_owner'];

        $this->repository->markDeliveryPublished((string) $rows['erp'], $event->getId(), $owner);
        $this->repository->rescheduleDelivery((string) $rows['crm'], $event->getId(), $owner, 1, new \DateTimeImmutable('+5 minutes'), 'timeout');

        self::assertSame(OutboxRepository::STATUS_FAILED, $this->fetchEvent($event->getId())['status']);
    }

    public function testExpiredProcessingLockIsResetToPending(): void
    {
        $event = $this->appendEvent(['erp', 'crm']);
        $this->repository->claimDeliveryBatch(10, 'worker-a', 60);
        $this->updateDelivery($event->getId(), ['locked_until' => self::storageTime('-1 second')]);

        self::assertSame(1, $this->repository->resetExpiredProcessingLocks());

        $expired = $this->fetchDelivery($event->getId());
        self::assertSame(OutboxRepository::STATUS_PENDING, $expired['status']);
        self::assertNull($expired['lock_owner']);
        self::assertSame(OutboxRepository::STATUS_PROCESSING, $this->fetchDelivery($event->getId(), 'crm')['status']);
    }

    public function testResultIsNotStoredForAWorkerThatLostItsLock(): void
    {
        $this->appendEvent();
        $this->appendEvent();
        $this->appendEvent();
        $rows  = $this->repository->claimDeliveryBatch(10, 'worker-a', 60);
        $owner = (string) $rows[0]['delivery_lock_owner'];

        // The lock expired and another worker took the deliveries over.
        $this->connection->executeStatement("UPDATE `fib_outbox_delivery` SET `lock_owner` = 'worker-b:1'");

        self::assertFalse($this->repository->markDeliveryPublished((string) $rows[0]['delivery_id'], (string) $rows[0]['event_id'], $owner));
        self::assertFalse($this->repository->rescheduleDelivery(
            (string) $rows[1]['delivery_id'],
            (string) $rows[1]['event_id'],
            $owner,
            1,
            new \DateTimeImmutable('+5 minutes'),
            'HTTP 503',
        ));
        self::assertFalse($this->repository->markDeliveryDead((string) $rows[2]['delivery_id'], (string) $rows[2]['event_id'], $owner, 3, 'HTTP 400'));

        self::assertSame(3, (int) $this->connection->fetchOne(
            "SELECT COUNT(*) FROM `fib_outbox_delivery` WHERE `status` = 'processing' AND `lock_owner` = 'worker-b:1' AND `attempts` = 0",
        ));
    }

    public function testDeliveriesOfAnEventAreListedWithTheirAnswer(): void
    {
        $this->addRoute('checkout.order.*', ['erp', 'crm']);
        $event = DomainEvent::create('checkout.order.placed', 'order', 'o-1', []);
        $this->repository->append($event);
        $other = $this->appendEvent(['bi']);

        $claimed = $this->repository->claimDeliveryBatch(10, 'worker-a', 60);
        $rows    = array_column($claimed, 'delivery_id', 'target_key');
        $owner   = (string) $claimed[0]['delivery_lock_owner'];
        $this->repository->markDeliveryPublished((string) $rows['erp'], $event->getId(), $owner, new DeliveryResult(202, 'req-1', ['job' => 7]));
        $this->repository->markDeliveryDead((string) $rows['crm'], $event->getId(), $owner, 3, 'HTTP 422', 422);

        $deliveries = array_column($this->repository->fetchDeliveriesForEvent($event->getId()), null, 'destinationKey');

        self::assertEqualsCanonicalizing(['crm', 'erp'], array_keys($deliveries));
        self::assertSame('erp', $deliveries['erp']['destinationName']);
        self::assertSame(OutboxRepository::STATUS_PUBLISHED, $deliveries['erp']['status']);
        self::assertSame(202, $deliveries['erp']['httpStatus']);
        self::assertSame('req-1', $deliveries['erp']['remoteId']);
        self::assertSame(['job' => 7], $deliveries['erp']['details']);
        self::assertStringEndsWith('+00:00', (string) $deliveries['erp']['publishedAt']);
        self::assertSame(OutboxRepository::STATUS_DEAD, $deliveries['crm']['status']);
        self::assertSame(422, $deliveries['crm']['httpStatus']);
        self::assertSame('HTTP 422', $deliveries['crm']['lastError']);
        self::assertSame(3, $deliveries['crm']['attempts']);
        self::assertCount(1, $this->repository->fetchDeliveriesForEvent($other->getId()));
    }

    public function testOneDeadDeliveryIsRequeuedWithAFreshSetOfAttempts(): void
    {
        $event   = $this->appendEvent(['erp', 'crm']);
        $claimed = $this->repository->claimDeliveryBatch(10, 'worker-a', 60);
        $rows    = array_column($claimed, 'delivery_id', 'target_key');
        $owner   = (string) $claimed[0]['delivery_lock_owner'];
        $this->repository->markDeliveryDead((string) $rows['erp'], $event->getId(), $owner, 3, 'HTTP 400');
        $this->repository->markDeliveryDead((string) $rows['crm'], $event->getId(), $owner, 3, 'HTTP 400');

        self::assertTrue($this->repository->requeueDelivery((string) $rows['erp']));

        $requeued = $this->fetchDelivery($event->getId());
        self::assertSame(OutboxRepository::STATUS_PENDING, $requeued['status']);
        self::assertSame(0, (int) $requeued['attempts']);
        self::assertNull($requeued['last_error']);
        self::assertSame(OutboxRepository::STATUS_DEAD, $this->fetchDelivery($event->getId(), 'crm')['status']);
        self::assertSame(OutboxRepository::STATUS_FAILED, $this->fetchEvent($event->getId())['status']);
        self::assertCount(1, $this->repository->claimDeliveryBatch(10, 'worker-b', 60));
    }

    public function testOnlyADeadDeliveryCanBeRequeued(): void
    {
        $event     = $this->appendEvent();
        $pendingId = (string) $this->fetchDelivery($event->getId())['id'];

        self::assertFalse($this->repository->requeueDelivery($pendingId));
        self::assertFalse($this->repository->requeueDelivery(str_repeat('0', 32)));

        $rows = $this->repository->claimDeliveryBatch(10, 'worker-a', 60);
        $this->repository->markDeliveryPublished($pendingId, $event->getId(), (string) $rows[0]['delivery_lock_owner']);

        self::assertFalse($this->repository->requeueDelivery($pendingId));
        self::assertSame(OutboxRepository::STATUS_PUBLISHED, $this->fetchDelivery($event->getId())['status']);
    }

    public function testStatusCountsGroupEventsByStatus(): void
    {
        $published = $this->appendEvent();
        $rows      = $this->repository->claimDeliveryBatch(10, 'worker-a', 60);
        $this->repository->markDeliveryPublished((string) $rows[0]['delivery_id'], $published->getId(), (string) $rows[0]['delivery_lock_owner']);
        $this->appendEvent();
        $this->appendEvent();

        $counts = $this->repository->getStatusCounts();

        self::assertSame(2, $counts[OutboxRepository::STATUS_PENDING]);
        self::assertSame(1, $counts[OutboxRepository::STATUS_PUBLISHED]);
        self::assertSame(0, $counts[OutboxRepository::STATUS_DEAD]);
    }

    public function testDeliveredEventsOlderThanTheLimitAreDeletedWithTheirDeliveries(): void
    {
        $old    = $this->publishEvent('-100 days');
        $recent = $this->publishEvent('-10 days');

        self::assertSame(1, $this->repository->deletePublishedBefore(new \DateTimeImmutable('-90 days')));

        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM `fib_outbox_event` WHERE `id` = ?', [$old->getId()]));
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM `fib_outbox_delivery` WHERE `event_id` = ?', [$old->getId()]));
        self::assertSame(OutboxRepository::STATUS_PUBLISHED, $this->fetchEvent($recent->getId())['status']);
    }

    public function testEventsThatAreNotDeliveredAreKeptHoweverOld(): void
    {
        $pending = $this->appendEvent();
        $dead    = $this->appendEvent();
        $rows    = array_column($this->repository->claimDeliveryBatch(10, 'worker-a', 60), null, 'event_id');
        $this->repository->markDeliveryDead((string) $rows[$dead->getId()]['delivery_id'], $dead->getId(), (string) $rows[$dead->getId()]['delivery_lock_owner'], 3, 'HTTP 400');
        $this->connection->executeStatement('UPDATE `fib_outbox_event` SET `published_at` = ?, `created_at` = ?', [self::storageTime('-400 days'), self::storageTime('-400 days')]);

        self::assertSame(0, $this->repository->deletePublishedBefore(new \DateTimeImmutable('-90 days')));
        self::assertSame(2, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM `fib_outbox_event` WHERE `id` IN (?, ?)', [$pending->getId(), $dead->getId()]));
    }

    public function testCleanupDeletesTheOldestFirstAndStopsAtItsLimit(): void
    {
        $oldest = $this->publishEvent('-300 days');
        $older  = $this->publishEvent('-200 days');

        self::assertSame(1, $this->repository->deletePublishedBefore(new \DateTimeImmutable('-90 days'), 1));
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM `fib_outbox_event` WHERE `id` = ?', [$oldest->getId()]));
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM `fib_outbox_event` WHERE `id` = ?', [$older->getId()]));
    }

    private function publishEvent(string $publishedAt): DomainEvent
    {
        $event = $this->appendEvent();
        $rows  = $this->repository->claimDeliveryBatch(1, 'worker-a', 60);
        $this->repository->markDeliveryPublished((string) $rows[0]['delivery_id'], $event->getId(), (string) $rows[0]['delivery_lock_owner']);
        $this->connection->update('fib_outbox_event', ['published_at' => self::storageTime($publishedAt)], ['id' => $event->getId()]);

        return $event;
    }
}
