<?php

declare(strict_types=1);

namespace Fib\OutboxBridge\Tests\Unit\Core\Outbox\Config;

use Fib\OutboxBridge\Core\Outbox\Config\OutboxSettings;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\System\SystemConfig\SystemConfigService;

#[CoversClass(OutboxSettings::class)]
final class OutboxSettingsTest extends TestCase
{
    #[DataProvider('lockSeconds')]
    public function testLockOutlastsOneDelivery(int $configured, int $expected): void
    {
        $config = $this->createStub(SystemConfigService::class);
        $config->method('getInt')->willReturn($configured);

        self::assertSame($expected, (new OutboxSettings($config))->getLockSeconds());
    }

    /**
     * @return iterable<string, array{int, int}>
     */
    public static function lockSeconds(): iterable
    {
        yield 'unset' => [0, 30];

        yield 'shorter than a delivery may take' => [5, 30];

        yield 'configured' => [120, 120];

        yield 'capped' => [5000, 900];
    }

    #[DataProvider('retentionDays')]
    public function testRetentionIsOffWhenUnsetAndCapped(int $configured, int $expected): void
    {
        $config = $this->createStub(SystemConfigService::class);
        $config->method('getInt')->willReturn($configured);

        self::assertSame($expected, (new OutboxSettings($config))->getRetentionDays());
    }

    /**
     * @return iterable<string, array{int, int}>
     */
    public static function retentionDays(): iterable
    {
        yield 'unset keeps everything' => [0, 0];

        yield 'negative keeps everything' => [-5, 0];

        yield 'configured' => [90, 90];

        yield 'capped at ten years' => [99999, 3650];
    }
}
