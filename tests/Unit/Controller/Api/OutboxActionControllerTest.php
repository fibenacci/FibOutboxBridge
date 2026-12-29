<?php

declare(strict_types=1);

namespace Fib\OutboxBridge\Tests\Unit\Controller\Api;

use Fib\OutboxBridge\Controller\Api\OutboxActionController;
use Fib\OutboxBridge\Core\Outbox\Destination\OutboxDestinationStrategyRegistry;
use Fib\OutboxBridge\Core\Outbox\Repository\OutboxRepository;
use Fib\OutboxBridge\Core\Outbox\Service\OutboxDispatcher;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Routing\Attribute\Route;

#[CoversClass(OutboxActionController::class)]
final class OutboxActionControllerTest extends TestCase
{
    private const DELIVERY_ID = '0123456789abcdef0123456789abcdef';

    #[DataProvider('routes')]
    public function testRouteRequiresItsOutboxPrivilege(string $method, string $privilege): void
    {
        $attributes = (new \ReflectionMethod(OutboxActionController::class, $method))->getAttributes(Route::class);

        self::assertCount(1, $attributes);
        self::assertSame([$privilege], $attributes[0]->newInstance()->getDefaults()['_acl'] ?? null);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function routes(): iterable
    {
        yield 'dispatch a batch' => ['dispatch', 'fib_outbox.editor'];

        yield 'reset stuck deliveries' => ['resetStuck', 'fib_outbox.editor'];

        yield 'requeue dead deliveries' => ['requeueDead', 'fib_outbox.editor'];

        yield 'list destination types' => ['destinationTypes', 'fib_outbox.viewer'];

        yield 'list the deliveries of an event' => ['eventDeliveries', 'fib_outbox.viewer'];

        yield 'requeue one delivery' => ['requeueDelivery', 'fib_outbox.editor'];
    }

    public function testEveryActionIsCovered(): void
    {
        $actions = [];

        foreach ((new \ReflectionClass(OutboxActionController::class))->getMethods() as $method) {
            if ($method->getDeclaringClass()->getName() === OutboxActionController::class && $method->getAttributes(Route::class) !== []) {
                $actions[] = $method->getName();
            }
        }

        sort($actions);

        self::assertSame(['destinationTypes', 'dispatch', 'eventDeliveries', 'requeueDead', 'requeueDelivery', 'resetStuck'], $actions);
    }

    public function testRequeueingADeadDeliveryAnswersNoContent(): void
    {
        $repository = $this->createMock(OutboxRepository::class);
        $repository->expects(self::once())->method('requeueDelivery')->with(self::DELIVERY_ID)->willReturn(true);

        $response = $this->createController($repository)->requeueDelivery(self::DELIVERY_ID);

        self::assertSame(204, $response->getStatusCode());
    }

    public function testRequeueingADeliveryThatIsNotDeadAnswersConflict(): void
    {
        $repository = $this->createMock(OutboxRepository::class);
        $repository->method('requeueDelivery')->willReturn(false);

        $response = $this->createController($repository)->requeueDelivery(self::DELIVERY_ID);

        self::assertSame(409, $response->getStatusCode());
        self::assertStringContainsString('FIB_OUTBOX__DELIVERY_NOT_DEAD', (string) $response->getContent());
    }

    public function testDeliveriesOfAnEventAreReturnedAsData(): void
    {
        $repository = $this->createMock(OutboxRepository::class);
        $repository->method('fetchDeliveriesForEvent')->with(self::DELIVERY_ID)->willReturn([['id' => 'd-1']]);

        $response = $this->createController($repository)->eventDeliveries(self::DELIVERY_ID);

        self::assertSame('{"data":[{"id":"d-1"}]}', $response->getContent());
    }

    private function createController(OutboxRepository $repository): OutboxActionController
    {
        return new OutboxActionController(
            $this->createMock(OutboxDispatcher::class),
            $repository,
            new OutboxDestinationStrategyRegistry([]),
        );
    }
}
