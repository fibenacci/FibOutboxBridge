<?php

declare(strict_types=1);

namespace Fib\OutboxBridge\Core\Outbox\Destination;

/**
 * What a destination answered to a successful delivery. It is stored with the delivery, so an operator can
 * trace it on the receiving side. Details hold delivery metadata only, never payload or personal data.
 */
final class DeliveryResult
{
    /**
     * @param null|string          $remoteId the receiver's own id for the request, when it names one
     * @param array<string, mixed> $details
     */
    public function __construct(
        public readonly ?int $httpStatus = null,
        public readonly ?string $remoteId = null,
        public readonly array $details = [],
    ) {
    }
}
