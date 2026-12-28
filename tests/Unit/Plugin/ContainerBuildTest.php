<?php

declare(strict_types=1);

namespace Fib\OutboxBridge\Tests\Unit\Plugin;

use Fib\OutboxBridge\Core\Outbox\Destination\Strategy\CentrifugoOutboxDestinationStrategy;
use Fib\OutboxBridge\Core\Outbox\Destination\Strategy\WebhookOutboxDestinationStrategy;
use Fib\OutboxBridge\FibOutboxBridge;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;

#[CoversClass(FibOutboxBridge::class)]
final class ContainerBuildTest extends TestCase
{
    /**
     * @param class-string $strategy
     */
    #[DataProvider('httpStrategies')]
    public function testHttpDestinationUsesThePluginsOwnClient(string $strategy): void
    {
        $container = $this->buildContainer();

        self::assertTrue($container->hasDefinition('fib_outbox.http_client'));
        self::assertEquals(new Reference('fib_outbox.http_client'), $container->getDefinition($strategy)->getArgument('$httpClient'));
    }

    /**
     * @return iterable<string, array{class-string}>
     */
    public static function httpStrategies(): iterable
    {
        yield 'webhook' => [WebhookOutboxDestinationStrategy::class];

        yield 'centrifugo' => [CentrifugoOutboxDestinationStrategy::class];
    }

    private function buildContainer(): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.environment', 'test');

        (new FibOutboxBridge(true, \dirname(__DIR__, 3)))->build($container);

        return $container;
    }
}
