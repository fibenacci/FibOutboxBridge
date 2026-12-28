<?php

declare(strict_types=1);

namespace Fib\OutboxBridge;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Plugin;
use Shopware\Core\Framework\Plugin\Context\UninstallContext;

class FibOutboxBridge extends Plugin
{
    public function uninstall(UninstallContext $uninstallContext): void
    {
        if ($uninstallContext->keepUserData()) {
            return;
        }

        // The delivery table references the event table, so it goes first.
        $this->container->get(Connection::class)->executeStatement(<<<'SQL'
            DROP TABLE IF EXISTS
                `fib_outbox_delivery`,
                `fib_outbox_route`,
                `fib_outbox_event`,
                `fib_outbox_destination`,
                `fib_outbox_target`
            SQL);
    }
}
