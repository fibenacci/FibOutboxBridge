<?php

declare(strict_types=1);

namespace Fib\OutboxBridge\Core\Outbox\Destination\Exception;

/**
 * A failed delivery that is worth repeating, with the HTTP status the destination answered, when there was one.
 * Any other exception is retried as well; this one only adds the status to the stored attempt.
 */
class DeliveryFailedException extends \RuntimeException
{
    public function __construct(
        string $message,
        private readonly ?int $httpStatus = null,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    public function getHttpStatus(): ?int
    {
        return $this->httpStatus;
    }
}
