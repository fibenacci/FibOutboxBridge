<?php

declare(strict_types=1);

namespace Fib\OutboxBridge\Tests\Unit\Controller\Api;

use Fib\OutboxBridge\Controller\Api\OutboxActionController;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Routing\Attribute\Route;

#[CoversClass(OutboxActionController::class)]
final class OutboxActionControllerTest extends TestCase
{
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

        self::assertSame(['destinationTypes', 'dispatch', 'requeueDead', 'resetStuck'], $actions);
    }
}
