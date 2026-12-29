<?php

declare(strict_types=1);

namespace Fib\OutboxBridge\Tests\Unit\ScheduledTask;

use Fib\OutboxBridge\Core\Outbox\Config\OutboxSettings;
use Fib\OutboxBridge\Core\Outbox\Repository\OutboxRepository;
use Fib\OutboxBridge\Core\Outbox\Service\OutboxDispatcher;
use Fib\OutboxBridge\ScheduledTask\DispatchOutboxTaskHandler;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\System\SystemConfig\SystemConfigService;

#[CoversClass(DispatchOutboxTaskHandler::class)]
final class DispatchOutboxTaskHandlerTest extends TestCase
{
    public function testRunDeliversABatchAndDeletesWhatIsPastItsRetention(): void
    {
        $dispatcher = $this->createMock(OutboxDispatcher::class);
        $dispatcher->expects(self::once())->method('dispatchBatch')->with(50, 'scheduled-task');

        $repository = $this->createMock(OutboxRepository::class);
        $repository->expects(self::once())->method('deletePublishedBefore')->with(self::callback(
            static function (\DateTimeImmutable $before): bool {
                $days = (new \DateTimeImmutable())->diff($before)->days;

                return $days === 90 && $before < new \DateTimeImmutable();
            },
        ));

        $this->createHandler($dispatcher, $repository, retentionDays: 90)->run();
    }

    public function testRunDeletesNothingWhenRetentionIsOff(): void
    {
        $repository = $this->createMock(OutboxRepository::class);
        $repository->expects(self::never())->method('deletePublishedBefore');

        $this->createHandler($this->createMock(OutboxDispatcher::class), $repository, retentionDays: 0)->run();
    }

    private function createHandler(
        OutboxDispatcher $dispatcher,
        OutboxRepository $repository,
        int $retentionDays,
    ): DispatchOutboxTaskHandler {
        $config = $this->createStub(SystemConfigService::class);
        $config->method('getInt')->willReturnMap([
            ['FibOutboxBridge.config.dispatchBatchSize', null, 50],
            ['FibOutboxBridge.config.retentionDays', null, $retentionDays],
        ]);

        return new DispatchOutboxTaskHandler(
            $this->createStub(EntityRepository::class),
            new NullLogger(),
            $dispatcher,
            new OutboxSettings($config),
            $repository,
        );
    }
}
