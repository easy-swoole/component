<?php

declare(strict_types=1);

namespace EasySwoole\Component\Tests\Coroutine;

use EasySwoole\Component\Coroutine\Parallel;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Swoole\Coroutine;
use Swoole\Timer;
use Throwable;

final class ParallelTest extends TestCase
{
    public function testBoundedConcurrencyAndRegistrationOrder(): void
    {
        $active = $peak = 0;
        $batch = new Parallel(2);
        $expected = ['slow' => null, 'fast' => false, 42 => 0, 'last' => []];
        $batch->add('slow', static fn () => 'overwritten');
        foreach ($expected as $key => $value) {
            $batch->add($key, static function () use (&$active, &$peak, $value) {
                $peak = max($peak, ++$active);
                Coroutine::sleep($value === null ? 0.04 : 0.005);
                --$active;
                return $value;
            });
        }
        Coroutine\run(static function () use ($batch, &$results): void {
            $results = $batch->wait();
        });
        self::assertSame(2, $peak);
        self::assertSame(0, $active);
        self::assertSame($expected, $results);
        self::assertFalse($batch->timedOut());
    }

    public function testSlotIsHeldUntilDeferredCleanupFinishes(): void
    {
        $events = [];
        $batch = new Parallel(1);
        $batch->add('first', static function () use (&$events) {
            Coroutine::defer(static function () use (&$events) {
                Coroutine::sleep(0.002);
                $events[] = 'cleanup';
            });
            return false;
        })->add('second', static function () use (&$events) {
            $events[] = 'second';
            return null;
        });
        Coroutine\run(static function () use ($batch, &$events, &$results) {
            $results = $batch->wait();
            $events[] = 'returned';
        });
        self::assertSame(['cleanup', 'second', 'returned'], $events);
        self::assertSame(['first' => false, 'second' => null], $results);
    }

    public function testCancellationStopsDispatchWithoutReportingTimeout(): void
    {
        $batch = new Parallel(1);
        $queuedStarted = false;
        $batch->add('ready', static fn () => 1)
            ->add('busy', static fn () => Coroutine::sleep(0.03))
            ->add('queued', static function () use (&$queuedStarted) {
                $queuedStarted = true;
            });
        Coroutine\run(static function () use ($batch, &$results, &$canceled) {
            $cid = Coroutine::getCid();
            Timer::after(2, static fn () => Coroutine::cancel($cid));
            $results = $batch->wait();
            $canceled = Coroutine::isCanceled();
        });
        self::assertTrue($canceled);
        self::assertFalse($batch->timedOut());
        self::assertFalse($queuedStarted);
        self::assertSame(['ready' => 1], $results);
    }

    public function testResultIsExcludedWhenCleanupExceedsDeadline(): void
    {
        $batch = (new Parallel())->add('late', static function () {
            Coroutine::defer(static fn () => Coroutine::sleep(0.04));
            return 42;
        });
        Coroutine\run(static function () use ($batch, &$results) {
            $results = $batch->wait(0.005);
        });
        self::assertTrue($batch->timedOut());
        self::assertSame([], $results);
    }

    public function testTimeoutReturnsPartialResultsAndStopsDispatch(): void
    {
        $events = [];
        $batch = new Parallel(1);
        $batch->add('first', static fn () => 1);
        $batch->add('late', static function () use (&$events) {
            Coroutine::sleep(0.08);
            $events[] = 'finished';
            return 2;
        });
        $batch->add('queued', static function () use (&$events) {
            $events[] = 'unexpected';
        });
        Coroutine\run(static function () use ($batch, &$events, &$results) {
            $results = $batch->wait(0.01);
            $events[] = 'returned';
        });
        self::assertTrue($batch->timedOut());
        self::assertSame(['first' => 1], $results);
        self::assertSame(['returned', 'finished'], $events);
    }

    public function testOnlyResultsCompletedBeforeBlockingTaskExceedsDeadlineAreReturned(): void
    {
        $batch = (new Parallel(2))
            ->add('early', static fn () => 'ready')
            ->add('late', static function () {
                // 模拟不会主动挂起的 CPU 任务。
                $end = hrtime(true) + 25_000_000;
                while (hrtime(true) < $end) {
                }
                return 'late';
            });
        Coroutine\run(static function () use ($batch, &$results) {
            $results = $batch->wait(0.01);
        });
        self::assertTrue($batch->timedOut());
        self::assertSame(['early' => 'ready'], $results);
    }

    public function testExceptionIsRethrownInCaller(): void
    {
        $error = new RuntimeException('failed');
        $events = [];
        $batch = (new Parallel())->add('failure', static function () use ($error, &$events) {
            Coroutine::defer(static function () use (&$events) {
                Coroutine::sleep(0.002);
                $events[] = 'cleanup';
            });
            throw $error;
        });
        Coroutine\run(static function () use ($batch, &$events) {
            try {
                $batch->wait();
            } catch (Throwable $e) {
                $events[] = $e;
            }
        });
        self::assertSame(['cleanup', $error], $events);
    }

    public function testBatchIsSingleUse(): void
    {
        $batch = new Parallel();
        self::assertSame([], $batch->wait());
        $this->expectException(LogicException::class);
        $batch->wait();
    }

    public function testConcurrencyMustBePositive(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Parallel(0);
    }
}
