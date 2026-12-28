<?php

declare(strict_types=1);

namespace Fib\OutboxBridge;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Api\Acl\Role\AclRoleDefinition;
use Shopware\Core\Framework\Plugin;
use Shopware\Core\Framework\Plugin\Context\UninstallContext;

class FibOutboxBridge extends Plugin
{
    public function enrichPrivileges(): array
    {
        return [
            AclRoleDefinition::ALL_ROLE_KEY => [
                'fib_outbox_event:read',
                'fib_outbox_destination:read',
                'fib_outbox_destination:create',
                'fib_outbox_destination:update',
                'fib_outbox_destination:delete',
                'fib_outbox_target:read',
                'fib_outbox_target:create',
                'fib_outbox_target:update',
                'fib_outbox_target:delete',
                'fib_outbox_route:read',
                'fib_outbox_route:create',
                'fib_outbox_route:update',
                'fib_outbox_route:delete',
            ],
        ];
    }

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
