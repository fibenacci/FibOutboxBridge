<?php

declare(strict_types=1);

namespace Fib\OutboxBridge\Tests\Integration\Core\Outbox\Service;

use Fib\OutboxBridge\Core\Outbox\Config\OutboxSettings;
use Fib\OutboxBridge\Core\Outbox\Destination\DeliveryResult;
use Fib\OutboxBridge\Core\Outbox\Destination\Exception\DeliveryFailedException;
use Fib\OutboxBridge\Core\Outbox\Destination\Exception\PermanentDeliveryException;
use Fib\OutboxBridge\Core\Outbox\Destination\OutboxDestinationStrategyRegistry;
use Fib\OutboxBridge\Core\Outbox\Domain\DomainEvent;
use Fib\OutboxBridge\Core\Outbox\Flow\OutboxDeliveryResultEvent;
use Fib\OutboxBridge\Core\Outbox\Publisher\OutboxTargetPublisher;
use Fib\OutboxBridge\Core\Outbox\Repository\OutboxRepository;
use Fib\OutboxBridge\Core\Outbox\Security\OutboxCredentialResolverInterface;
use Fib\OutboxBridge\Core\Outbox\Service\OutboxDispatcher;
use Fib\OutboxBridge\Tests\Integration\DatabaseTestCase;
use Fib\OutboxBridge\Tests\Support\RecordingStrategy;
use PHPUnit\Framework\Attributes\CoversClass;
use Psr\Log\NullLogger;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

#[CoversClass(OutboxDispatcher::class)]
final class OutboxDispatcherTest extends DatabaseTestCase
{
    public function testDueDeliveryIsPublishedThroughItsStrategy(): void
    {
        $event    = $this->appendEvent();
        $strategy = new RecordingStrategy();

        $result = $this->createDispatcher($strategy)->dispatchBatch();

        self::assertSame(['claimed' => 1, 'published' => 1, 'retried' => 0, 'dead' => 0, 'errors' => 0, 'expired' => 0, 'skipped' => 0], $result);
        self::assertCount(1, $strategy->published);
        self::assertSame($event->getId(), $strategy->published[0]['event']->getId());
        self::assertSame(['orderId' => 'order-1'], $strategy->published[0]['event']->getPayload());
        self::assertSame('erp', $strategy->published[0]['context']['key']);
        self::assertSame(['url' => 'https://example.test'], $strategy->published[0]['config']);
        self::assertSame(OutboxRepository::STATUS_PUBLISHED, $this->fetchDelivery($event->getId())['status']);
        self::assertSame(OutboxRepository::STATUS_PUBLISHED, $this->fetchEvent($event->getId())['status']);
    }

    public function testPublishedDeliveryIsNotSentAgainByTheNextBatch(): void
    {
        $this->appendEvent();
        $strategy   = new RecordingStrategy();
        $dispatcher = $this->createDispatcher($strategy);

        $dispatcher->dispatchBatch();
        $second = $dispatcher->dispatchBatch();

        self::assertSame(0, $second['claimed']);
        self::assertCount(1, $strategy->published);
    }

    public function testFailedDeliveryIsRescheduledWithBackoff(): void
    {
        $event = $this->appendEvent();

        $result = $this->createDispatcher(new RecordingStrategy(failure: new \RuntimeException('HTTP 503')))->dispatchBatch();

        self::assertSame(['claimed' => 1, 'published' => 0, 'retried' => 1, 'dead' => 0, 'errors' => 1, 'expired' => 0, 'skipped' => 0], $result);

        $delivery = $this->fetchDelivery($event->getId());
        self::assertSame(OutboxRepository::STATUS_FAILED, $delivery['status']);
        self::assertSame(1, (int) $delivery['attempts']);
        self::assertSame('HTTP 503', $delivery['last_error']);
        self::assertGreaterThan(self::storageTime('+50 seconds'), $delivery['available_at']);
        self::assertLessThan(self::storageTime('+70 seconds'), $delivery['available_at']);
    }

    public function testBackoffDoublesWithEveryAttempt(): void
    {
        $event = $this->appendEvent();
        $this->updateDelivery($event->getId(), ['attempts' => 2]);

        $this->createDispatcher(new RecordingStrategy(failure: new \RuntimeException('HTTP 503')))->dispatchBatch();

        $delivery = $this->fetchDelivery($event->getId());
        self::assertSame(3, (int) $delivery['attempts']);
        self::assertGreaterThan(self::storageTime('+230 seconds'), $delivery['available_at']);
        self::assertLessThan(self::storageTime('+250 seconds'), $delivery['available_at']);
    }

    public function testDeliveryIsDeadAfterTheLastAttemptAndAnnouncesIt(): void
    {
        $event = $this->appendEvent();
        $this->updateDelivery($event->getId(), ['attempts' => 2]);

        $announced       = [];
        $eventDispatcher = $this->createMock(EventDispatcherInterface::class);
        $eventDispatcher->expects(self::once())->method('dispatch')->willReturnCallback(
            static function (object $dispatched, ?string $name) use (&$announced): object {
                $announced = [$dispatched, $name];

                return $dispatched;
            },
        );

        $result = $this->createDispatcher(
            new RecordingStrategy(failure: new \RuntimeException('HTTP 400')),
            maxAttempts: 3,
            eventDispatcher: $eventDispatcher,
        )->dispatchBatch();

        self::assertSame(['claimed' => 1, 'published' => 0, 'retried' => 0, 'dead' => 1, 'errors' => 1, 'expired' => 0, 'skipped' => 0], $result);

        $delivery = $this->fetchDelivery($event->getId());
        self::assertSame(OutboxRepository::STATUS_DEAD, $delivery['status']);
        self::assertSame(3, (int) $delivery['attempts']);
        self::assertSame(OutboxRepository::STATUS_DEAD, $this->fetchEvent($event->getId())['status']);

        self::assertInstanceOf(OutboxDeliveryResultEvent::class, $announced[0]);
        self::assertSame(OutboxDeliveryResultEvent::EVENT_NAME_FAILED, $announced[1]);
    }

    public function testDeliveryOfAWorkerThatDiedIsDeliveredByTheNextBatch(): void
    {
        $event = $this->appendEvent();
        $this->repository->claimDeliveryBatch(10, 'crashed-worker', 60);
        $this->updateDelivery($event->getId(), ['locked_until' => self::storageTime('-1 second')]);
        $strategy = new RecordingStrategy();

        $result = $this->createDispatcher($strategy)->dispatchBatch();

        self::assertSame(['claimed' => 1, 'published' => 1, 'retried' => 0, 'dead' => 0, 'errors' => 0, 'expired' => 1, 'skipped' => 0], $result);
        self::assertCount(1, $strategy->published);

        $delivery = $this->fetchDelivery($event->getId());
        self::assertSame(OutboxRepository::STATUS_PUBLISHED, $delivery['status']);
        self::assertSame(1, (int) $delivery['attempts']);
    }

    public function testDeliveryThatKeepsKillingItsWorkerEndsDeadAndAnnouncesIt(): void
    {
        $event = $this->appendEvent();
        $this->updateDelivery($event->getId(), ['attempts' => 2]);
        $this->repository->claimDeliveryBatch(10, 'crashed-worker', 60);
        $this->updateDelivery($event->getId(), ['locked_until' => self::storageTime('-1 second')]);

        $announced       = [];
        $eventDispatcher = $this->createMock(EventDispatcherInterface::class);
        $eventDispatcher->expects(self::once())->method('dispatch')->willReturnCallback(
            static function (object $dispatched, ?string $name) use (&$announced): object {
                $announced = [$dispatched, $name];

                return $dispatched;
            },
        );
        $strategy = new RecordingStrategy();

        $result = $this->createDispatcher($strategy, maxAttempts: 3, eventDispatcher: $eventDispatcher)->dispatchBatch();

        self::assertSame(['claimed' => 0, 'published' => 0, 'retried' => 0, 'dead' => 1, 'errors' => 0, 'expired' => 1, 'skipped' => 0], $result);
        self::assertSame([], $strategy->published);
        self::assertSame(OutboxRepository::STATUS_DEAD, $this->fetchDelivery($event->getId())['status']);
        self::assertInstanceOf(OutboxDeliveryResultEvent::class, $announced[0]);
        self::assertSame(OutboxDeliveryResultEvent::EVENT_NAME_FAILED, $announced[1]);
    }

    public function testPermanentFailureIsDeadOnTheFirstAttemptAndAnnouncesIt(): void
    {
        $event = $this->appendEvent();

        $announced       = [];
        $eventDispatcher = $this->createMock(EventDispatcherInterface::class);
        $eventDispatcher->expects(self::once())->method('dispatch')->willReturnCallback(
            static function (object $dispatched, ?string $name) use (&$announced): object {
                $announced = [$dispatched, $name];

                return $dispatched;
            },
        );

        $result = $this->createDispatcher(
            new RecordingStrategy(failure: new PermanentDeliveryException('HTTP 400')),
            eventDispatcher: $eventDispatcher,
        )->dispatchBatch();

        self::assertSame(['claimed' => 1, 'published' => 0, 'retried' => 0, 'dead' => 1, 'errors' => 1, 'expired' => 0, 'skipped' => 0], $result);

        $delivery = $this->fetchDelivery($event->getId());
        self::assertSame(OutboxRepository::STATUS_DEAD, $delivery['status']);
        self::assertSame(1, (int) $delivery['attempts']);
        self::assertSame('HTTP 400', $delivery['last_error']);
        self::assertSame(OutboxDeliveryResultEvent::EVENT_NAME_FAILED, $announced[1]);
    }

    public function testAnswerOfTheDestinationIsStoredWithTheDelivery(): void
    {
        $event  = $this->appendEvent();
        $answer = new DeliveryResult(202, 'req-4711', ['jobId' => 'job-9']);

        $this->createDispatcher(new RecordingStrategy(result: $answer))->dispatchBatch();

        $delivery = $this->fetchDelivery($event->getId());
        self::assertSame(202, (int) $delivery['http_status']);
        self::assertSame('req-4711', $delivery['remote_id']);
        self::assertSame(['jobId' => 'job-9'], json_decode((string) $delivery['details'], true));
    }

    public function testHttpStatusOfAFailedAttemptIsStoredWithTheDelivery(): void
    {
        $retried = $this->appendEvent();
        $this->createDispatcher(new RecordingStrategy(failure: new DeliveryFailedException('HTTP 503', 503)))->dispatchBatch();

        self::assertSame(503, (int) $this->fetchDelivery($retried->getId())['http_status']);
    }

    public function testHttpStatusOfARejectedDeliveryIsStoredWithTheDelivery(): void
    {
        $event = $this->appendEvent();
        $this->createDispatcher(new RecordingStrategy(failure: new PermanentDeliveryException('HTTP 422', 422)))->dispatchBatch();

        $delivery = $this->fetchDelivery($event->getId());
        self::assertSame(OutboxRepository::STATUS_DEAD, $delivery['status']);
        self::assertSame(422, (int) $delivery['http_status']);
    }

    public function testFailureWithoutAnHttpAnswerStoresNoStatus(): void
    {
        $event = $this->appendEvent();
        $this->createDispatcher(new RecordingStrategy(failure: new \RuntimeException('connection refused')))->dispatchBatch();

        self::assertNull($this->fetchDelivery($event->getId())['http_status']);
    }

    public function testEachDeliveryGetsAFullLockWhenItsTurnComes(): void
    {
        $this->appendEvent();
        $this->appendEvent();

        $locksSeenAtPublish = [];
        $strategy           = new RecordingStrategy(onPublish: function (DomainEvent $event, array $context) use (&$locksSeenAtPublish): void {
            $locksSeenAtPublish[] = (string) $this->connection->fetchOne(
                'SELECT `locked_until` FROM `fib_outbox_delivery` WHERE `id` = :id',
                ['id' => $context['deliveryId']],
            );

            // The delivery in front took so long that the lock of the one behind it ran out.
            $this->connection->executeStatement(
                'UPDATE `fib_outbox_delivery` SET `locked_until` = :past WHERE `id` != :id AND `status` = :processing',
                ['past' => self::storageTime('-1 second'), 'id' => $context['deliveryId'], 'processing' => OutboxRepository::STATUS_PROCESSING],
            );
        });

        $result = $this->createDispatcher($strategy)->dispatchBatch();

        self::assertSame(2, $result['published']);
        self::assertCount(2, $locksSeenAtPublish);
        self::assertGreaterThan(self::storageTime('+50 seconds'), $locksSeenAtPublish[1]);
    }

    public function testDeliveryTakenOverByAnotherWorkerIsLeftToThatWorker(): void
    {
        $this->appendEvent();
        $this->appendEvent();

        $strategy = new RecordingStrategy(onPublish: function (DomainEvent $event, array $context): void {
            $this->connection->executeStatement(
                'UPDATE `fib_outbox_delivery` SET `lock_owner` = :other WHERE `id` != :id AND `status` = :processing',
                ['other' => 'other-worker:1', 'id' => $context['deliveryId'], 'processing' => OutboxRepository::STATUS_PROCESSING],
            );
        });

        $result = $this->createDispatcher($strategy)->dispatchBatch();

        self::assertSame(
            ['claimed' => 2, 'published' => 1, 'retried' => 0, 'dead' => 0, 'errors' => 0, 'expired' => 0, 'skipped' => 1],
            $result,
        );
        self::assertCount(1, $strategy->published);

        $left = $this->connection->fetchAssociative(
            'SELECT `status`, `lock_owner`, `attempts` FROM `fib_outbox_delivery` WHERE `status` != :published',
            ['published' => OutboxRepository::STATUS_PUBLISHED],
        );

        self::assertSame(['status' => OutboxRepository::STATUS_PROCESSING, 'lock_owner' => 'other-worker:1', 'attempts' => 0], [
            'status'     => $left['status'] ?? null,
            'lock_owner' => $left['lock_owner'] ?? null,
            'attempts'   => (int) ($left['attempts'] ?? -1),
        ]);
    }

    public function testResultIsLeftToTheWorkerThatTookTheDeliveryOverMeanwhile(): void
    {
        $event = $this->appendEvent();

        $strategy = new RecordingStrategy(onPublish: function (DomainEvent $published, array $context): void {
            $this->connection->executeStatement(
                'UPDATE `fib_outbox_delivery` SET `lock_owner` = :other WHERE `id` = :id',
                ['other' => 'other-worker:1', 'id' => $context['deliveryId']],
            );
        });

        $result = $this->createDispatcher($strategy)->dispatchBatch();

        self::assertSame(
            ['claimed' => 1, 'published' => 0, 'retried' => 0, 'dead' => 0, 'errors' => 0, 'expired' => 0, 'skipped' => 1],
            $result,
        );

        $delivery = $this->fetchDelivery($event->getId());
        self::assertSame(OutboxRepository::STATUS_PROCESSING, $delivery['status']);
        self::assertSame('other-worker:1', $delivery['lock_owner']);
    }

    public function testDeliveryForAnUnregisteredTypeIsRetriedNotLost(): void
    {
        $event = $this->appendEvent(type: 'carrier-pigeon');

        $result = $this->createDispatcher(new RecordingStrategy())->dispatchBatch();

        self::assertSame(1, $result['retried']);
        self::assertStringContainsString('"carrier-pigeon"', (string) $this->fetchDelivery($event->getId())['last_error']);
    }

    public function testOneFailingDeliveryDoesNotStopTheRestOfTheBatch(): void
    {
        $failing = $this->appendEvent(type: 'failing');
        $working = $this->appendEvent();
        $good    = new RecordingStrategy();

        $result = $this->createDispatcher($good, new RecordingStrategy('failing', new \RuntimeException('down')))->dispatchBatch();

        self::assertSame(2, $result['claimed']);
        self::assertSame(1, $result['published']);
        self::assertSame(1, $result['retried']);
        self::assertSame(OutboxRepository::STATUS_FAILED, $this->fetchDelivery($failing->getId())['status']);
        self::assertSame(OutboxRepository::STATUS_PUBLISHED, $this->fetchDelivery($working->getId())['status']);
    }

    private function createDispatcher(
        RecordingStrategy $strategy,
        ?RecordingStrategy $secondStrategy = null,
        int $maxAttempts = 5,
        ?EventDispatcherInterface $eventDispatcher = null,
    ): OutboxDispatcher {
        $settings = $this->createStub(OutboxSettings::class);
        $settings->method('getDispatchBatchSize')->willReturn(50);
        $settings->method('getLockSeconds')->willReturn(60);
        $settings->method('getMaxAttempts')->willReturn($maxAttempts);

        $resolver = $this->createStub(OutboxCredentialResolverInterface::class);
        $resolver->method('resolveConfig')->willReturnArgument(0);

        $strategies = $secondStrategy === null ? [$strategy] : [$strategy, $secondStrategy];

        return new OutboxDispatcher(
            $this->repository,
            new OutboxTargetPublisher(new OutboxDestinationStrategyRegistry($strategies), $resolver),
            $settings,
            $eventDispatcher ?? $this->createStub(EventDispatcherInterface::class),
            new NullLogger(),
        );
    }
}
