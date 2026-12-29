<?php

declare(strict_types=1);

namespace Fib\OutboxBridge\Core\Outbox\Destination\Exception;

/**
 * Thrown by a destination strategy when repeating the delivery cannot succeed, for example a rejected payload
 * or missing permission. The dispatcher marks the delivery dead at once instead of retrying it.
 */
class PermanentDeliveryException extends DeliveryFailedException
{
}
