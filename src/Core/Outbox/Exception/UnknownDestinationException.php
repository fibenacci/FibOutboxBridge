<?php

declare(strict_types=1);

namespace Fib\OutboxBridge\Core\Outbox\Exception;

class UnknownDestinationException extends \RuntimeException
{
    public function __construct(string $technicalName)
    {
        parent::__construct(sprintf('No active outbox destination with the technical name "%s".', $technicalName));
    }
}
