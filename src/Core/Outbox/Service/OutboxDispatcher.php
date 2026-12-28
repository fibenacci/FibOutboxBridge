<?php

declare(strict_types=1);

namespace Fib\OutboxBridge\Core\Outbox\Service;

use Fib\OutboxBridge\Core\Outbox\Config\OutboxSettings;
use Fib\OutboxBridge\Core\Outbox\Destination\Exception\DeliveryFailedException;
use Fib\OutboxBridge\Core\Outbox\Destination\Exception\PermanentDeliveryException;
use Fib\OutboxBridge\Core\Outbox\Domain\DomainEvent;
use Fib\OutboxBridge\Core\Outbox\Flow\OutboxDeliveryResultEvent;
use Fib\OutboxBridge\Core\Outbox\Publisher\OutboxTargetPublisher;
use Fib\OutboxBridge\Core\Outbox\Repository\OutboxRepository;
use Psr\Log\LoggerInterface;
use Shopware\Core\Framework\Context;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

class OutboxDispatcher
{
    public function __construct(
        private readonly OutboxRepository $repository,
        private readonly OutboxTargetPublisher $targetPublisher,
        private readonly OutboxSettings $settings,
        private readonly EventDispatcherInterface $eventDispatcher,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @return array<string, int>
     */
    public function dispatchBatch(?int $limit = null, ?string $workerId = null): array
    {
        $batchLimit = $limit ?? $this->settings->getDispatchBatchSize();
        $worker     = $workerId;

        if (empty($worker)) {
            $worker = sprintf('outbox-%s', bin2hex(random_bytes(6)));
        }

        $this->repository->seedMissingDeliveries($batchLimit);

        $expired = $this->repository->releaseExpiredLocks($this->settings->getMaxAttempts());

        foreach ($expired['dead'] as $row) {
            $this->dispatchDeadDeliveryEvent(
                DomainEvent::fromOutboxRow($row),
                $this->buildTargetFromRow($row),
                (string) $row['delivery_id'],
                (int) $row['delivery_attempts'],
                OutboxRepository::LOCK_EXPIRED_ERROR,
            );
        }

        $rows = $this->repository->claimDeliveryBatch($batchLimit, $worker, $this->settings->getLockSeconds());

        $result = [
            'claimed'   => count($rows),
            'published' => 0,
            'retried'   => 0,
            'dead'      => count($expired['dead']),
            'errors'    => 0,
            'expired'   => $expired['released'],
            'skipped'   => 0,
        ];

        foreach ($rows as $row) {
            $deliveryId = (string) $row['delivery_id'];
            $eventId    = (string) $row['event_id'];

            if ($deliveryId === '' || $eventId === '') {
                continue;
            }

            // The batch is delivered one by one, so the lock taken at claim time may have run out by now.
            $lockOwner = (string) $row['delivery_lock_owner'];

            if (!$this->repository->renewLock($deliveryId, $lockOwner, $this->settings->getLockSeconds())) {
                ++$result['skipped'];

                continue;
            }

            $target = $this->buildTargetFromRow($row);
            $event  = DomainEvent::fromOutboxRow($row);

            try {
                $deliveryResult = $this->targetPublisher->publish($event, $target, [
                    'deliveryId' => $deliveryId,
                ]);
            } catch (\Throwable $exception) {
                ++$result['errors'];
                $attempts     = ((int) ($row['delivery_attempts'] ?? 0)) + 1;
                $errorMessage = $exception->getMessage();
                $isPermanent  = $exception instanceof PermanentDeliveryException;
                $httpStatus   = $exception instanceof DeliveryFailedException ? $exception->getHttpStatus() : null;

                if ($isPermanent || $attempts >= $this->settings->getMaxAttempts()) {
                    $stored = $this->repository->markDeliveryDead(
                        $deliveryId,
                        $eventId,
                        $lockOwner,
                        $attempts,
                        $errorMessage,
                        $httpStatus,
                    );

                    if ($stored) {
                        ++$result['dead'];
                        $this->dispatchDeadDeliveryEvent($event, $target, $deliveryId, $attempts, $errorMessage);
                    } else {
                        $this->skipLostDelivery($result, $deliveryId, $eventId);
                    }
                } else {
                    $backoff     = sprintf('+%d seconds', $this->getBackoffSeconds($attempts));
                    $availableAt = (new \DateTimeImmutable())->modify($backoff);
                    $stored      = $this->repository->rescheduleDelivery(
                        $deliveryId,
                        $eventId,
                        $lockOwner,
                        $attempts,
                        $availableAt,
                        $errorMessage,
                        $httpStatus,
                    );

                    if ($stored) {
                        ++$result['retried'];
                    } else {
                        $this->skipLostDelivery($result, $deliveryId, $eventId);
                    }
                }

                $this->logger->error('Outbox delivery publish failed.', [
                    'deliveryId' => $deliveryId,
                    'eventId'    => $eventId,
                    'targetId'   => $target['id'] ?? '',
                    'targetKey'  => $target['key'] ?? '',
                    'attempts'   => $attempts,
                    'error'      => $exception,
                ]);

                continue;
            }

            if ($this->repository->markDeliveryPublished($deliveryId, $eventId, $lockOwner, $deliveryResult)) {
                ++$result['published'];
            } else {
                $this->skipLostDelivery($result, $deliveryId, $eventId);
            }
        }

        return $result;
    }

    /**
     * The lock went to another worker while this one was delivering; that worker stores the result.
     *
     * @param array<string, int> $result
     */
    private function skipLostDelivery(array &$result, string $deliveryId, string $eventId): void
    {
        ++$result['skipped'];

        $this->logger->warning('Outbox delivery lost its lock before the result was stored.', [
            'deliveryId' => $deliveryId,
            'eventId'    => $eventId,
        ]);
    }

    private function getBackoffSeconds(int $attempts): int
    {
        $power   = max(0, min(10, $attempts - 1));
        $seconds = 60 * (2 ** $power);

        return min(86400, $seconds);
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array{id: string, key: string, type: string, config: array<string, mixed>}
     */
    private function buildTargetFromRow(array $row): array
    {
        $config = [];

        if (!empty($row['target_config'])) {
            $decodedConfig = json_decode((string) $row['target_config'], true);
            $config        = $decodedConfig === (array) $decodedConfig ? $decodedConfig : [];
        }

        $destinationId = (string) $row['destination_id'];
        $targetKey     = (string) $row['target_key'];
        $targetType    = (string) $row['target_type'];

        return [
            'id'     => $destinationId === '' ? $targetKey : $destinationId,
            'key'    => $targetKey,
            'type'   => $targetType,
            'config' => $config,
        ];
    }

    /**
     * @param array{id: string, key: string, type: string, config: array<string, mixed>} $target
     */
    private function dispatchDeadDeliveryEvent(
        DomainEvent $event,
        array $target,
        string $deliveryId,
        int $attempt,
        string $errorMessage,
    ): void {
        $resultEvent = new OutboxDeliveryResultEvent(
            Context::createDefaultContext(),
            $event,
            $deliveryId,
            (string) $target['id'],
            (string) $target['key'],
            (string) $target['type'],
            ($target['config'] ?? null) === (array) ($target['config'] ?? null) ? $target['config'] : [],
            $attempt,
            'dead',
            $errorMessage
        );

        $this->eventDispatcher->dispatch($resultEvent, OutboxDeliveryResultEvent::EVENT_NAME_FAILED);
    }
}
