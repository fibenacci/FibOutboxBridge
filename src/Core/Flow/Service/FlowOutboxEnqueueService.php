<?php

declare(strict_types=1);

namespace Fib\OutboxBridge\Core\Flow\Service;

use Fib\OutboxBridge\Core\Outbox\Domain\DomainEvent;
use Fib\OutboxBridge\Core\Outbox\Repository\OutboxRepository;
use Shopware\Core\Content\Flow\Dispatching\StorableFlow;
use Shopware\Core\Framework\Uuid\Uuid;

class FlowOutboxEnqueueService
{
    private const AGGREGATES = [
        'orderId'        => 'order',
        'customerId'     => 'customer',
        'productId'      => 'product',
        'promotionId'    => 'promotion',
        'salesChannelId' => 'sales_channel',
    ];

    public function __construct(
        private readonly OutboxDestinationSelector $destinationSelector,
        private readonly OutboxRepository $outboxRepository,
    ) {
    }

    /**
     * @return bool false when the action names no active destination
     */
    public function enqueueForConfiguredDestination(StorableFlow $flow, string $actionName): bool
    {
        $config = $flow->getConfig();

        if (empty($config['destinationId'])) {
            return false;
        }

        $destination = $this->destinationSelector->getActiveDestinationById(
            (string) $config['destinationId'],
            (string) ($config['destinationType'] ?? '') ?: null
        );

        if ($destination === null) {
            return false;
        }

        $eventName = $flow->getName();

        if ($eventName === '') {
            $eventName = 'fib.outbox.enqueue.destination.v1';
        }

        [$aggregateType, $aggregateId] = $this->resolveAggregate($flow);

        $event = DomainEvent::create(
            $eventName,
            $aggregateType ?? 'flow_event',
            $aggregateId ?? Uuid::randomHex(),
            ['sourceEventName' => $eventName] + $this->collectIds($flow),
            [
                'source'         => $actionName,
                'flowSequenceId' => $this->resolveSequenceId($flow),
                'destinationKey' => $destination['key'],
            ],
            dedupeKey: !empty($config['oncePerSubject']) && $aggregateId !== null
                ? sprintf('%s:%s:%s', $eventName, $destination['key'], $aggregateId)
                : null,
        );

        // A second event for the same subject stores nothing; that is what the action asked for.
        $this->outboxRepository->appendWithDestinations($event, [$destination]);

        return true;
    }

    /**
     * The event carries ids only. What the flow stores beyond them, such as the mail recipients or the context
     * token, stays out of the outbox; a destination loads what it needs when it sends.
     *
     * @return array<string, string>
     */
    private function collectIds(StorableFlow $flow): array
    {
        $ids = [];

        foreach ($flow->stored() as $key => $value) {
            if (\is_string($value) && $value !== '' && str_ends_with((string) $key, 'Id')) {
                $ids[(string) $key] = $value;
            }
        }

        ksort($ids);

        return $ids;
    }

    /**
     * @return array{0: ?string, 1: ?string}
     */
    private function resolveAggregate(StorableFlow $flow): array
    {
        foreach (self::AGGREGATES as $key => $type) {
            $value = $flow->getStore($key);

            if (\is_string($value) && $value !== '') {
                return [$type, $value];
            }
        }

        return [null, null];
    }

    private function resolveSequenceId(StorableFlow $flow): ?string
    {
        try {
            return $flow->getFlowState()->getSequenceId();
        } catch (\Throwable) {
            return null;
        }
    }
}
