<?php

declare(strict_types=1);

namespace Fib\OutboxBridge\Tests\Integration\Core\Flow;

use Fib\OutboxBridge\Core\Flow\Service\FlowOutboxEnqueueService;
use Fib\OutboxBridge\Core\Flow\Service\OutboxDestinationSelector;
use Fib\OutboxBridge\Tests\Integration\DatabaseTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Content\Flow\Dispatching\StorableFlow;
use Shopware\Core\Framework\Context;

#[CoversClass(FlowOutboxEnqueueService::class)]
final class FlowOutboxEnqueueServiceTest extends DatabaseTestCase
{
    private const ACTION = 'action.fib.outbox.send.to.destination';

    private FlowOutboxEnqueueService $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->service = new FlowOutboxEnqueueService(new OutboxDestinationSelector($this->connection), $this->repository);
        $this->addDestination('google_ads');
    }

    public function testOrderFlowIsStoredForTheOrderWithOneDeliveryToTheChosenDestination(): void
    {
        self::assertTrue($this->service->enqueueForConfiguredDestination($this->paidOrderFlow('order-1'), self::ACTION));

        $event = $this->onlyEvent();
        self::assertSame('state_enter.order_transaction.state.paid', $event['event_name']);
        self::assertSame('order', $event['aggregate_type']);
        self::assertSame('order-1', $event['aggregate_id']);
        self::assertSame('pending', $this->fetchDelivery($event['id'], 'google_ads')['status']);
    }

    public function testPayloadCarriesIdsOnlyAndNeitherEntitiesNorMailDataNorTheContextToken(): void
    {
        $this->service->enqueueForConfiguredDestination($this->paidOrderFlow('order-1'), self::ACTION);

        self::assertSame(
            [
                'sourceEventName' => 'state_enter.order_transaction.state.paid',
                'customerId'      => 'customer-1',
                'orderId'         => 'order-1',
                'salesChannelId'  => 'channel-1',
            ],
            json_decode((string) $this->onlyEvent()['payload'], true),
        );
    }

    public function testEveryRunStoresAnEventUnlessTheActionAsksForOncePerSubject(): void
    {
        $this->service->enqueueForConfiguredDestination($this->paidOrderFlow('order-1'), self::ACTION);
        $this->service->enqueueForConfiguredDestination($this->paidOrderFlow('order-1'), self::ACTION);

        self::assertSame(2, $this->countEvents());
    }

    public function testOncePerSubjectStoresTheSecondRunForTheSameOrderOnlyOnce(): void
    {
        $once = ['oncePerSubject' => true];

        self::assertTrue($this->service->enqueueForConfiguredDestination($this->paidOrderFlow('order-1', $once), self::ACTION));
        self::assertTrue($this->service->enqueueForConfiguredDestination($this->paidOrderFlow('order-1', $once), self::ACTION));
        self::assertSame(1, $this->countEvents());

        $this->service->enqueueForConfiguredDestination($this->paidOrderFlow('order-2', $once), self::ACTION);
        self::assertSame(2, $this->countEvents());
    }

    public function testOncePerSubjectDoesNotMergeRunsThatHaveNoSubject(): void
    {
        $flow = fn (): StorableFlow => $this->flow('newsletter.register', ['contextToken' => 'secret'], ['oncePerSubject' => true]);

        $this->service->enqueueForConfiguredDestination($flow(), self::ACTION);
        $this->service->enqueueForConfiguredDestination($flow(), self::ACTION);

        self::assertSame(2, $this->countEvents());
    }

    public function testUnknownOrInactiveDestinationStoresNothing(): void
    {
        $this->addDestination('off', isActive: false);

        $unknown  = $this->flow('checkout.order.placed', ['orderId' => 'order-1'], ['destinationId' => md5('nope')]);
        $inactive = $this->flow('checkout.order.placed', ['orderId' => 'order-1'], ['destinationId' => md5('off')]);
        $missing  = $this->flow('checkout.order.placed', ['orderId' => 'order-1'], ['destinationId' => null]);

        self::assertFalse($this->service->enqueueForConfiguredDestination($unknown, self::ACTION));
        self::assertFalse($this->service->enqueueForConfiguredDestination($inactive, self::ACTION));
        self::assertFalse($this->service->enqueueForConfiguredDestination($missing, self::ACTION));
        self::assertSame(0, $this->countEvents());
    }

    /**
     * @param array<string, mixed> $config
     */
    private function paidOrderFlow(string $orderId, array $config = []): StorableFlow
    {
        return $this->flow(
            'state_enter.order_transaction.state.paid',
            [
                'orderId'        => $orderId,
                'customerId'     => 'customer-1',
                'salesChannelId' => 'channel-1',
                'contextToken'   => 'secret-token',
                'mailStruct'     => ['recipients' => ['buyer@example.test' => 'Test Buyer']],
            ],
            $config,
            ['order' => new OrderEntity()],
        );
    }

    /**
     * @param array<string, mixed> $store
     * @param array<string, mixed> $config
     * @param array<string, mixed> $data
     */
    private function flow(string $name, array $store, array $config = [], array $data = []): StorableFlow
    {
        $flow = new StorableFlow($name, Context::createDefaultContext(), $store, $data);
        $flow->setConfig($config + ['destinationId' => md5('google_ads'), 'destinationType' => 'recording']);

        return $flow;
    }

    /**
     * @return array<string, mixed>
     */
    private function onlyEvent(): array
    {
        self::assertSame(1, $this->countEvents());

        return (array) $this->connection->fetchAssociative('SELECT * FROM `fib_outbox_event`');
    }

    private function countEvents(): int
    {
        return (int) $this->connection->fetchOne('SELECT COUNT(*) FROM `fib_outbox_event`');
    }
}
