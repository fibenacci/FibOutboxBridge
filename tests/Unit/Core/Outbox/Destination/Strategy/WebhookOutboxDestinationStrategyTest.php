<?php

declare(strict_types=1);

namespace Fib\OutboxBridge\Tests\Unit\Core\Outbox\Destination\Strategy;

use Fib\OutboxBridge\Core\Outbox\Destination\Exception\DeliveryFailedException;
use Fib\OutboxBridge\Core\Outbox\Destination\Exception\PermanentDeliveryException;
use Fib\OutboxBridge\Core\Outbox\Destination\Strategy\WebhookOutboxDestinationStrategy;
use Fib\OutboxBridge\Core\Outbox\Domain\DomainEvent;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(WebhookOutboxDestinationStrategy::class)]
final class WebhookOutboxDestinationStrategyTest extends TestCase
{
    private const CONTEXT = ['id' => 'destination-1', 'key' => 'erp', 'deliveryId' => 'delivery-1'];

    /**
     * @var list<array{request: Request}>
     */
    private array $history = [];

    public function testEventIsPostedAsJsonWithTheOutboxHeaders(): void
    {
        $event = $this->createEvent();

        $this->createStrategy(new Response(204))->publish($event, self::CONTEXT, [
            'url'     => 'https://erp.example.test/hook',
            'headers' => ['X-Api-Key' => 'k'],
        ]);

        self::assertCount(1, $this->history);
        $request = $this->history[0]['request'];
        self::assertSame('POST', $request->getMethod());
        self::assertSame('https://erp.example.test/hook', (string) $request->getUri());
        self::assertSame($event->getId(), $request->getHeaderLine('X-Event-Id'));
        self::assertSame('checkout.order.placed', $request->getHeaderLine('X-Event-Name'));
        self::assertSame('destination-1', $request->getHeaderLine('X-Outbox-Destination-Id'));
        self::assertSame('erp', $request->getHeaderLine('X-Outbox-Destination-Key'));
        self::assertSame('delivery-1', $request->getHeaderLine('X-Outbox-Delivery-Id'));
        self::assertSame('delivery-1', $request->getHeaderLine('Idempotency-Key'));
        self::assertSame('k', $request->getHeaderLine('X-Api-Key'));
        self::assertSame($event->toArray(), json_decode((string) $request->getBody(), true));
    }

    public function testDeliveryIdHeaderIsLeftOutWhenThereIsNoDelivery(): void
    {
        $this->createStrategy(new Response(200))->publish(
            $this->createEvent(),
            ['id'  => 'destination-1', 'key' => 'erp', 'deliveryId' => ''],
            ['url' => 'https://erp.example.test/hook'],
        );

        self::assertFalse($this->history[0]['request']->hasHeader('X-Outbox-Delivery-Id'));
        self::assertFalse($this->history[0]['request']->hasHeader('Idempotency-Key'));
    }

    #[DataProvider('permanentStatusCodes')]
    public function testClientErrorIsPermanent(int $status): void
    {
        $this->expectException(PermanentDeliveryException::class);
        $this->expectExceptionMessage(sprintf('HTTP %d', $status));

        $this->createStrategy(new Response($status))->publish($this->createEvent(), self::CONTEXT, ['url' => 'https://erp.example.test/hook']);
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function permanentStatusCodes(): iterable
    {
        yield 'bad request' => [400];

        yield 'unauthorized' => [401];

        yield 'forbidden' => [403];

        yield 'not found' => [404];

        yield 'unprocessable' => [422];
    }

    #[DataProvider('retryableStatusCodes')]
    public function testServerErrorAndThrottlingAreRetryable(int $status): void
    {
        try {
            $this->createStrategy(new Response($status))->publish($this->createEvent(), self::CONTEXT, ['url' => 'https://erp.example.test/hook']);
            self::fail('The strategy accepted a failed response.');
        } catch (\RuntimeException $exception) {
            self::assertNotInstanceOf(PermanentDeliveryException::class, $exception);
            self::assertStringContainsString(sprintf('HTTP %d', $status), $exception->getMessage());
        }
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function retryableStatusCodes(): iterable
    {
        yield 'request timeout' => [408];

        yield 'too early' => [425];

        yield 'too many requests' => [429];

        yield 'server error' => [500];

        yield 'unavailable' => [503];

        yield 'redirect' => [302];
    }

    public function testSuccessReportsTheStatusAndTheReceiversRequestId(): void
    {
        $result = $this->createStrategy(new Response(202, ['X-Request-Id' => 'req-4711']))
            ->publish($this->createEvent(), self::CONTEXT, ['url' => 'https://erp.example.test/hook']);

        self::assertSame(202, $result->httpStatus);
        self::assertSame('req-4711', $result->remoteId);
    }

    public function testSuccessWithoutARequestIdReportsNone(): void
    {
        $result = $this->createStrategy(new Response(204))
            ->publish($this->createEvent(), self::CONTEXT, ['url' => 'https://erp.example.test/hook']);

        self::assertSame(204, $result->httpStatus);
        self::assertNull($result->remoteId);
    }

    public function testFailureCarriesTheHttpStatus(): void
    {
        try {
            $this->createStrategy(new Response(503))
                ->publish($this->createEvent(), self::CONTEXT, ['url' => 'https://erp.example.test/hook']);
            self::fail('A 503 must fail the delivery.');
        } catch (DeliveryFailedException $exception) {
            self::assertSame(503, $exception->getHttpStatus());
        }
    }

    public function testConnectionFailureIsRetryable(): void
    {
        $failure = new ConnectException('Connection refused', new Request('POST', 'https://erp.example.test/hook'));

        try {
            $this->createStrategy($failure)->publish($this->createEvent(), self::CONTEXT, ['url' => 'https://erp.example.test/hook']);
            self::fail('The strategy swallowed a connection failure.');
        } catch (\RuntimeException $exception) {
            self::assertNotInstanceOf(PermanentDeliveryException::class, $exception);
            self::assertStringContainsString('Connection refused', $exception->getMessage());
        }
    }

    public function testMissingUrlIsRejectedBeforeAnyRequest(): void
    {
        $strategy = $this->createStrategy(new Response(200));

        try {
            $strategy->publish($this->createEvent(), self::CONTEXT, []);
            self::fail('The strategy accepted a config without a URL.');
        } catch (\RuntimeException) {
            self::assertSame([], $this->history);
        }
    }

    private function createStrategy(Response|\Throwable $answer): WebhookOutboxDestinationStrategy
    {
        $stack = HandlerStack::create(new MockHandler([$answer]));
        $stack->push(Middleware::history($this->history));

        return new WebhookOutboxDestinationStrategy(new Client(['handler' => $stack, 'allow_redirects' => false]));
    }

    private function createEvent(): DomainEvent
    {
        return DomainEvent::create('checkout.order.placed', 'order', 'order-1', ['orderId' => 'order-1']);
    }
}
