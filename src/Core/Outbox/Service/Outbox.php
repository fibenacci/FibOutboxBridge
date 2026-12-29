<?php

declare(strict_types=1);

namespace Fib\OutboxBridge\Core\Outbox\Service;

use Fib\OutboxBridge\Core\Flow\Service\OutboxDestinationSelector;
use Fib\OutboxBridge\Core\Outbox\Domain\DomainEvent;
use Fib\OutboxBridge\Core\Outbox\Exception\UnknownDestinationException;
use Fib\OutboxBridge\Core\Outbox\Repository\OutboxRepository;

/**
 * The way in for code: stores an event for the destinations named. Call it inside the transaction that changes
 * the data the event is about, so both are stored or neither is.
 */
class Outbox
{
    public function __construct(
        private readonly OutboxRepository $repository,
        private readonly OutboxDestinationSelector $destinationSelector,
    ) {
    }

    /**
     * @param string ...$destinations technical names of the destinations
     *
     * @throws UnknownDestinationException when a name is not an active destination; nothing is stored then
     *
     * @return bool false when an event with the same dedupe key exists; nothing is stored then
     */
    public function enqueue(DomainEvent $event, string ...$destinations): bool
    {
        if ($destinations === []) {
            throw new \InvalidArgumentException('An outbox event needs at least one destination.');
        }

        $resolved = [];

        foreach (array_unique($destinations) as $technicalName) {
            $resolved[] = $this->destinationSelector->getActiveDestinationByTechnicalName($technicalName)
                ?? throw new UnknownDestinationException($technicalName);
        }

        return $this->repository->appendWithDestinations($event, $resolved);
    }
}
