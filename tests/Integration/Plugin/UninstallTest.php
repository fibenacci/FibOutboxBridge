<?php

declare(strict_types=1);

namespace Fib\OutboxBridge\Tests\Integration\Plugin;

use Doctrine\DBAL\Connection;
use Fib\OutboxBridge\FibOutboxBridge;
use Fib\OutboxBridge\Tests\Integration\DatabaseTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use Shopware\Core\Framework\Plugin\Context\UninstallContext;
use Symfony\Component\DependencyInjection\Container;

#[CoversClass(FibOutboxBridge::class)]
final class UninstallTest extends DatabaseTestCase
{
    protected function tearDown(): void
    {
        self::forgetSchema();
    }

    public function testUninstallRemovesEveryPluginTable(): void
    {
        $this->appendEvent();

        $this->uninstall(keepUserData: false);

        self::assertSame([], $this->pluginTables());
    }

    public function testUninstallKeepsTablesAndRowsWhenUserDataIsKept(): void
    {
        $event = $this->appendEvent();

        $this->uninstall(keepUserData: true);

        self::assertSame(
            ['fib_outbox_delivery', 'fib_outbox_destination', 'fib_outbox_event', 'fib_outbox_route', 'fib_outbox_target'],
            $this->pluginTables(),
        );
        self::assertSame($event->getId(), $this->fetchEvent($event->getId())['id']);
    }

    public function testUninstallTwiceIsHarmless(): void
    {
        $this->uninstall(keepUserData: false);
        $this->uninstall(keepUserData: false);

        self::assertSame([], $this->pluginTables());
    }

    private function uninstall(bool $keepUserData): void
    {
        $container = new Container();
        $container->set(Connection::class, $this->connection);

        $plugin = new FibOutboxBridge(true, \dirname(__DIR__, 3));
        $plugin->setContainer($container);

        $context = $this->createStub(UninstallContext::class);
        $context->method('keepUserData')->willReturn($keepUserData);

        $plugin->uninstall($context);
    }

    /**
     * @return list<string>
     */
    private function pluginTables(): array
    {
        /** @var list<string> $tables */
        $tables = $this->connection->fetchFirstColumn(<<<'SQL'
            SELECT table_name
            FROM information_schema.tables
            WHERE table_schema = DATABASE()
              AND table_name LIKE 'fib\_outbox\_%'
            ORDER BY table_name
            SQL);

        return $tables;
    }
}
