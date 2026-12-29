<?php

declare(strict_types=1);

namespace Fib\OutboxBridge\Core\Outbox\Config;

use Shopware\Core\System\SystemConfig\SystemConfigService;

class OutboxSettings
{
    private const CONFIG_PREFIX = 'FibOutboxBridge.config.';

    public function __construct(
        private readonly SystemConfigService $systemConfigService,
    ) {
    }

    public function getDispatchBatchSize(): int
    {
        $value = $this->systemConfigService->getInt(self::CONFIG_PREFIX . 'dispatchBatchSize');

        return max(1, min(1000, $value));
    }

    public function getLockSeconds(): int
    {
        $value = $this->systemConfigService->getInt(self::CONFIG_PREFIX . 'lockSeconds');

        // The floor keeps the lock longer than one delivery can take; a second worker would deliver it again.
        return max(30, min(900, $value));
    }

    public function getMaxAttempts(): int
    {
        $value = $this->systemConfigService->getInt(self::CONFIG_PREFIX . 'maxAttempts');

        return max(1, min(100, $value));
    }

    /**
     * @return int days a delivered event is kept; 0 keeps it for good
     */
    public function getRetentionDays(): int
    {
        $value = $this->systemConfigService->getInt(self::CONFIG_PREFIX . 'retentionDays');

        return max(0, min(3650, $value));
    }
}
