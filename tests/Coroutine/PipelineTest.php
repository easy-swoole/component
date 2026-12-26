<?php

declare(strict_types=1);

namespace EasySwoole\Component\Tests\Coroutine;

use EasySwoole\Component\Coroutine\Pipeline;
use LogicException;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Swoole\Coroutine;
use Swoole\Timer;
use Throwable;

final class PipelineTest extends TestCase
{
    public function testDrainsBufferedJobsAndWaitsForInFlightConsumers(): void
    {
        $jobs = [false, 0, '', [], 1, 2, 3];
        $expected = $jobs;
        $started = [];
        $active = $peak = $finished = 0;
        $pipe = (new Pipeline(concurrency: 2, capacity: 1))
            ->producer(static function () use (&$jobs) {
                return array_shift($jobs);
            })
            ->consumer(static function ($item) use (&$started, &$active, &$peak, &$finished) {
                $started[] = $item;
                $peak = max($peak, ++$active);
                Coroutine::sleep(0.005);
                ++$finished;
                --$active;
            });
        Coroutine\run(static function () use ($pipe, &$finished, &$atReturn, &$ok) {
            $ok = $pipe->run(1);
            $atReturn = $finished;
        });
        self::assertTrue($ok);
        self::assertSame(2, $peak);
        self::assertSame($expected, $started);
        self::assertSame(count($expected), $atReturn);
    }

    public function testRunWaitsForProducerAndConsumerDefers(): void
    {
        $events = [];
        $jobs = [1];
        $pipe = (new Pipeline(1, 1))
            ->producer(static function () use (&$jobs, &$events) {
                if (!$jobs) {
                    Coroutine::defer(static function () use (&$events) {
                        Coroutine::sleep(0.002);
                        $events[] = 'producer';
                    });
                }
                return array_pop($jobs);
            })
            ->consumer(static function () use (&$events) {
                Coroutine::defer(static function () use (&$events) {
                    Coroutine::sleep(0.002);
                    $events[] = 'consumer';
                });
            });
        Coroutine\run(static function () use ($pipe, &$events) {
            $events[] = $pipe->run();
        });
        self::assertTrue(array_pop($events));
        self::assertEqualsCanonicalizing(['producer', 'consumer'], $events);
    }

    public function testTimeoutIncludesDeferredCleanupWithoutCancelingIt(): void
    {
        $events = [];
        $pipe = (new Pipeline(1, 1))
            ->producer(static function () use (&$events) {
                Coroutine::defer(static function () use (&$events) {
                    Coroutine::sleep(0.04);
                    $events[] = 'cleanup';
                });
                return null;
            })
            ->consumer(static fn () => self::fail());
        Coroutine\run(static function () use ($pipe, &$events) {
            $events[] = $pipe->run(0.005);
        });
        self::assertSame([false, 'cleanup'], $events);
    }

    public function testTimeoutUnblocksFullQueueAndDoesNotStartMoreJobs(): void
    {
        $events = [];
        $produced = 0;
        $pipe = (new Pipeline(1, 1))
            ->producer(static function () use (&$produced) {
                return ++$produced;
            })
            ->consumer(static function ($job) use (&$events) {
                Coroutine::sleep(0.08);
                $events[] = $job;
            });
        Coroutine\run(static function () use ($pipe, &$events) {
            $events[] = $pipe->run(0.01);
        });
        self::assertSame([false, 1], $events);
        self::assertSame(3, $produced);
    }

    public function testFastCallbacksRespectTimeoutAndTimerInterrupt(): void
    {
        $results = [];
        Coroutine\run(static function () use (&$results) {
            foreach ([false, true] as $useTimer) {
                // 预留自然结束条件，避免中断逻辑回归时测试卡住。
                $limit = hrtime(true) + 300_000_000;
                $pipe = (new Pipeline(1, 1))
                    ->producer(static fn () => hrtime(true) < $limit ? 1 : null)
                    ->consumer(static fn () => null);
                if ($useTimer) {
                    Timer::after(2, $pipe->interrupt(...));
                }
                $results[] = $pipe->run($useTimer ? null : 0.01);
            }
        });
        self::assertSame([false, false], $results);
    }

    public function testInterruptDiscardsBufferedJobsAndLetsActiveConsumerFinish(): void
    {
        $events = [];
        $pipe = new Pipeline(1, 3);
        $pipe->producer(static fn () => 1)->consumer(static function () use (&$events) {
            $events[] = 'started';
            Coroutine::sleep(0.03);
            $events[] = 'finished';
        });
        Coroutine\run(static function () use ($pipe, &$events) {
            Timer::after(2, $pipe->interrupt(...));
            $events[] = $pipe->run(1);
        });
        self::assertSame(['started', 'finished', false], $events);
    }

    public function testLastConsumerFinishingPastDeadlineIsATimeout(): void
    {
        $jobs = [1];
        $pipe = (new Pipeline(1, 1))
            ->producer(static function () use (&$jobs) {
                return array_pop($jobs);
            })
            ->consumer(static function () {
                Coroutine::sleep(0.001);
                $end = hrtime(true) + 25_000_000;
                while (hrtime(true) < $end) {
                }
            });
        Coroutine\run(static function () use ($pipe, &$ok) {
            $ok = $pipe->run(0.01);
        });
        self::assertFalse($ok);
    }

    public function testInterruptStopsProducerAndConsumers(): void
    {
        $items = [];
        $pipe = new Pipeline(1, 1);
        $pipe->producer(static fn () => 'item')->consumer(static function ($item) use ($pipe, &$items) {
            $items[] = $item;
            $pipe->interrupt();
        });
        Coroutine\run(static function () use ($pipe, &$ok) {
            $ok = $pipe->run(1);
        });
        self::assertFalse($ok);
        self::assertSame(['item'], $items);
    }

    public function testFailuresReachCallerFromBothSidesOfQueue(): void
    {
        $events = [];
        Coroutine\run(static function () use (&$events) {
            $fail = static function () use (&$events) {
                Coroutine::defer(static function () use (&$events) {
                    Coroutine::sleep(0.002);
                    $events[] = 'cleanup';
                });
                throw new RuntimeException('failed');
            };
            $job = static fn () => 1;
            foreach ([[$fail, $job], [$job, $fail]] as [$producer, $consumer]) {
                try {
                    (new Pipeline(2, 1))->producer($producer)->consumer($consumer)->run(1);
                } catch (Throwable $exception) {
                    $events[] = $exception->getMessage();
                }
            }
        });
        self::assertSame(['cleanup', 'failed', 'cleanup', 'failed'], $events);
    }

    public function testEmptyPipelineIsSingleUse(): void
    {
        $pipe = (new Pipeline(1))->producer(static fn () => null)->consumer(static fn () => self::fail());
        Coroutine\run(static function () use ($pipe, &$ok) {
            $ok = $pipe->run();
        });
        self::assertTrue($ok);
        $this->expectException(LogicException::class);
        $pipe->run();
    }
}
