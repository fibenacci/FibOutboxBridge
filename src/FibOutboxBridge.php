<?php

declare(strict_types=1);

namespace Fib\OutboxBridge;

use Doctrine\DBAL\Connection;
use League\Flysystem\PhpseclibV3\SftpAdapter;
use Shopware\Core\Framework\Plugin;
use Shopware\Core\Framework\Plugin\Context\UninstallContext;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\XmlFileLoader;

class FibOutboxBridge extends Plugin
{
    public function build(ContainerBuilder $container): void
    {
        parent::build($container);

        // league/flysystem-sftp-v3 is optional; without it the sftp destination type does not exist.
        if (class_exists(SftpAdapter::class)) {
            $loader = new XmlFileLoader($container, new FileLocator(__DIR__ . '/Resources/config'));
            $loader->load('destination_sftp.xml');
        }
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
