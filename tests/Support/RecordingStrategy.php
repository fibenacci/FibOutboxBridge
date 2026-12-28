<?php

declare(strict_types=1);

namespace Fib\OutboxBridge\Tests\Support;

use Fib\OutboxBridge\Core\Outbox\Destination\DeliveryResult;
use Fib\OutboxBridge\Core\Outbox\Destination\OutboxDestinationStrategyInterface;
use Fib\OutboxBridge\Core\Outbox\Domain\DomainEvent;

final class RecordingStrategy implements OutboxDestinationStrategyInterface
{
    /**
     * @var list<array{event: DomainEvent, context: array<string, string>, config: array<string, mixed>}>
     */
    public array $published = [];

    public function __construct(
        private readonly string $type = 'recording',
        private readonly ?\Throwable $failure = null,
        private readonly ?\Closure $onPublish = null,
        private readonly ?DeliveryResult $result = null,
    ) {
    }

    public function getType(): string
    {
        return $this->type;
    }

    public function getLabel(): string
    {
        return 'Recording';
    }

    public function getConfigFields(): array
    {
        return [];
    }

    public function validateConfig(array $config): void
    {
    }

    public function publish(DomainEvent $event, array $context, array $config): DeliveryResult
    {
        if ($this->onPublish !== null) {
            ($this->onPublish)($event, $context);
        }

        if ($this->failure !== null) {
            throw $this->failure;
        }

        $this->published[] = ['event' => $event, 'context' => $context, 'config' => $config];

        return $this->result ?? new DeliveryResult();
    }
}
