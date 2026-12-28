<?php

declare(strict_types=1);

namespace Fib\OutboxBridge\Tests\Unit\Core\Outbox\Publisher;

use Fib\OutboxBridge\Core\Outbox\Destination\DeliveryResult;
use Fib\OutboxBridge\Core\Outbox\Destination\OutboxDestinationStrategyInterface;
use Fib\OutboxBridge\Core\Outbox\Destination\OutboxDestinationStrategyRegistry;
use Fib\OutboxBridge\Core\Outbox\Domain\DomainEvent;
use Fib\OutboxBridge\Core\Outbox\Publisher\OutboxTargetPublisher;
use Fib\OutboxBridge\Core\Outbox\Security\OutboxCredentialResolverInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(OutboxTargetPublisher::class)]
final class OutboxTargetPublisherTest extends TestCase
{
    public function testEventIsPublishedToTheStrategyOfTheTargetTypeWithResolvedConfig(): void
    {
        $event    = $this->createEvent();
        $answer   = new DeliveryResult(200, 'req-1');
        $strategy = $this->createMock(OutboxDestinationStrategyInterface::class);
        $strategy->method('getType')->willReturn('webhook');
        $strategy->expects(self::once())->method('validateConfig')->with(['apiKey' => 'resolved']);
        $strategy->expects(self::once())->method('publish')->with(
            $event,
            ['id'     => 'destination-1', 'key' => 'erp', 'deliveryId' => 'delivery-1'],
            ['apiKey' => 'resolved'],
        )->willReturn($answer);

        $resolver = $this->createMock(OutboxCredentialResolverInterface::class);
        $resolver->method('resolveConfig')->with(['apiKeyRef' => 'env:API_KEY'])->willReturn(['apiKey' => 'resolved']);

        $publisher = new OutboxTargetPublisher(new OutboxDestinationStrategyRegistry([$strategy]), $resolver);

        $result = $publisher->publish(
            $event,
            ['id'         => 'destination-1', 'key' => 'erp', 'type' => 'webhook', 'config' => ['apiKeyRef' => 'env:API_KEY']],
            ['deliveryId' => 'delivery-1'],
        );

        self::assertSame($answer, $result);
    }

    public function testUnknownTargetTypeIsRejectedNamingTheType(): void
    {
        $publisher = new OutboxTargetPublisher(
            new OutboxDestinationStrategyRegistry([]),
            $this->createStub(OutboxCredentialResolverInterface::class),
        );

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('"carrier-pigeon"');

        $publisher->publish($this->createEvent(), ['id' => 'd', 'key' => 'k', 'type' => 'carrier-pigeon', 'config' => []]);
    }

    public function testEmptyTargetTypeIsRejected(): void
    {
        $publisher = new OutboxTargetPublisher(
            new OutboxDestinationStrategyRegistry([]),
            $this->createStub(OutboxCredentialResolverInterface::class),
        );

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('empty destination type');

        $publisher->publish($this->createEvent(), ['id' => 'd', 'key' => 'k', 'type' => '', 'config' => []]);
    }

    private function createEvent(): DomainEvent
    {
        return DomainEvent::create('checkout.order.placed', 'order', 'order-1', ['orderId' => 'order-1']);
    }
}
