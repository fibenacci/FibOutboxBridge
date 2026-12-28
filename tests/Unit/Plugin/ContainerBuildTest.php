<?php

declare(strict_types=1);

namespace Fib\OutboxBridge\Tests\Unit\Plugin;

use Fib\OutboxBridge\Core\Outbox\Destination\Strategy\CentrifugoOutboxDestinationStrategy;
use Fib\OutboxBridge\Core\Outbox\Destination\Strategy\SftpOutboxDestinationStrategy;
use Fib\OutboxBridge\Core\Outbox\Destination\Strategy\WebhookOutboxDestinationStrategy;
use Fib\OutboxBridge\FibOutboxBridge;
use GuzzleHttp\Client;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;

#[CoversClass(FibOutboxBridge::class)]
final class ContainerBuildTest extends TestCase
{
    public function testSftpDestinationIsRegisteredWhenItsLibraryIsInstalled(): void
    {
        $container = $this->buildContainer();

        self::assertTrue($container->hasDefinition(SftpOutboxDestinationStrategy::class));
        self::assertTrue($container->getDefinition(SftpOutboxDestinationStrategy::class)->hasTag('fib_outbox.destination_strategy'));
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testSftpDestinationIsLeftOutWhenItsLibraryIsMissing(): void
    {
        $this->hideNamespace('League\Flysystem\PhpseclibV3\\');

        $container = $this->buildContainer();

        self::assertFalse($container->hasDefinition(SftpOutboxDestinationStrategy::class));
        self::assertTrue($container->hasDefinition(WebhookOutboxDestinationStrategy::class));
    }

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

    public function testHttpClientGivesUpOnASlowDestination(): void
    {
        $client = $this->buildContainer()->get('fib_outbox.http_client');

        self::assertInstanceOf(Client::class, $client);
        self::assertSame(5, $client->getConfig('connect_timeout'));
        self::assertSame(10, $client->getConfig('timeout'));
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

    /**
     * Makes every class below the namespace unloadable, as if its package were not installed.
     */
    private function hideNamespace(string $namespace): void
    {
        $loaders = spl_autoload_functions();

        foreach ($loaders as $loader) {
            spl_autoload_unregister($loader);
        }

        spl_autoload_register(static function (string $class) use ($namespace, $loaders): void {
            if (str_starts_with($class, $namespace)) {
                return;
            }

            foreach ($loaders as $loader) {
                $loader($class);

                if (class_exists($class, false) || interface_exists($class, false) || trait_exists($class, false) || enum_exists($class, false)) {
                    return;
                }
            }
        });
    }
}
