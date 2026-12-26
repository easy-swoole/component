<?php

declare(strict_types=1);

namespace EasySwoole\Component\Tests;

use EasySwoole\Component\Timer;
use PHPUnit\Framework\TestCase;
use Swoole\Coroutine;
use Swoole\Timer as NativeTimer;

final class TimerTest extends TestCase
{
    public function testNamedReplacementAndNumericNames(): void
    {
        Coroutine\run(static function () use (&$checks) {
            $timer = new Timer();
            $callback = static fn () => null;
            try {
                $old = $timer->loop(10000, $callback, 'worker');
                $new = $timer->loop(10000, $callback, 'worker');
                $checks[] = NativeTimer::exists($old);
                $checks[] = $timer->list() === [$new];
                $timer->loop(10000, $callback, (string) $new);
                $checks[] = $timer->clear((string) $new);
                $checks[] = NativeTimer::exists($new);
                $checks[] = $timer->clear($new);
                $checks[] = $timer->clear('worker');
                $timer->loop(10000, $callback, 5);
                $checks[] = $timer->clearByName(5);
            } finally {
                $timer->clearAll();
            }
        });
        self::assertSame([false, true, true, true, true, false, true], $checks);
    }

    public function testManagedTimersAreReleasedBeforeReusingTheInstance(): void
    {
        $timer = new Timer();
        $events = [];
        for ($i = 0; $i < 2; ++$i) {
            Coroutine\run(static function () use ($timer, &$events) {
                $timer->loop(1, static function (int $id) use ($timer, &$events) {
                    $events[] = $timer->clear($id);
                    $events[] = $timer->clear('tick');
                }, 'tick');
            });
            self::assertSame([], $timer->list());
        }
        self::assertSame([true, false, true, false], $events);
    }

    public function testClearAllDoesNotAffectForeignTimers(): void
    {
        Coroutine\run(static function () use (&$state) {
            $timer = new Timer();
            $other = new Timer();
            $callback = static fn () => null;
            $external = NativeTimer::tick(10000, $callback);
            $foreign = $other->after(10000, $callback);
            try {
                $timer->loop(10000, $callback);
                $timer->after(10000, $callback);
                $timer->clearAll();
                $state = [$timer->list(), $timer->clear($external), NativeTimer::exists($external), $other->list() === [$foreign]];
            } finally {
                $other->clearAll();
                NativeTimer::clear($external);
            }
        });
        self::assertSame([[], false, true, true], $state);
    }

    public function testCallbacksReceiveParamsAndReleaseTheirIds(): void
    {
        $timer = new Timer();
        Coroutine\run(static function () use ($timer, &$results) {
            $timer->loop(2, static function ($id, $value) use ($timer, &$results) {
                $timer->clear($id);
                $results['loop'] = $value;
            }, 'named', 10);
            $timer->after(3, static function ($value) use (&$results) {
                $results['after'] = $value;
            }, 42);
        });
        self::assertSame(10, $results['loop']);
        self::assertSame(42, $results['after']);
        self::assertSame([], $timer->list());
    }
}
