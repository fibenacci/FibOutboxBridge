<?php

declare(strict_types=1);

namespace Fib\OutboxBridge\Core\Outbox\Publisher;

use Fib\OutboxBridge\Core\Outbox\Destination\DeliveryResult;
use Fib\OutboxBridge\Core\Outbox\Destination\OutboxDestinationStrategyRegistry;
use Fib\OutboxBridge\Core\Outbox\Domain\DomainEvent;
use Fib\OutboxBridge\Core\Outbox\Security\OutboxCredentialResolverInterface;

class OutboxTargetPublisher
{
    public function __construct(
        private readonly OutboxDestinationStrategyRegistry $strategyRegistry,
        private readonly OutboxCredentialResolverInterface $credentialResolver,
    ) {
    }

    /**
     * @param array{id: string, key: string, type: string, config: array<string, mixed>} $target
     * @param null|array{deliveryId?: string}                                            $deliveryContext
     */
    public function publish(
        DomainEvent $event,
        array $target,
        ?array $deliveryContext = null,
    ): DeliveryResult {
        if (empty($target['type'])) {
            throw new \RuntimeException('Outbox delivery has empty destination type.');
        }

        $strategy = $this->strategyRegistry->getByType($target['type']);

        if ($strategy === null) {
            $message = sprintf('No outbox destination strategy registered for type "%s".', $target['type']);

            throw new \RuntimeException($message);
        }

        $config     = $target['config'] ?? [];
        $deliveryId = '';

        if (!empty($deliveryContext['deliveryId'])) {
            $deliveryId = $deliveryContext['deliveryId'];
        }

        $context = [
            'id'         => $target['id'],
            'key'        => $target['key'],
            'deliveryId' => $deliveryId,
        ];

        $resolvedConfig = $this->credentialResolver->resolveConfig($config);

        $strategy->validateConfig($resolvedConfig);

        return $strategy->publish($event, $context, $resolvedConfig);
    }
}
