<?php

declare(strict_types=1);

namespace EasySwoole\Component\Coroutine;

use InvalidArgumentException;
use LogicException;
use RuntimeException;
use Swoole\Coroutine;
use Swoole\Coroutine\Channel;
use Throwable;

/** 一次性执行一批具名任务，每个任务使用独立的协程上下文。 */
final class Parallel
{
    /** @var array<int|string, callable> */
    private array $tasks = [];
    private bool $started = false;
    private bool $timedOut = false;

    public function __construct(private readonly int $concurrency = 64)
    {
        if ($concurrency < 1) {
            throw new InvalidArgumentException('Concurrency must be positive');
        }
    }

    public function add(int|string $key, callable $task): self
    {
        if ($this->started) {
            throw new LogicException('Parallel has already started');
        }
        $this->tasks[$key] = $task;
        return $this;
    }

    public function timedOut(): bool
    {
        return $this->timedOut;
    }

    /**
     * timeout 单位为秒。超时后只返回已完成的结果，停止派发，已启动任务可自行结束。
     * 任务完成包括执行其 defer。等待被取消时返回已有结果，timedOut() 保持 false。
     * 任务异常在调用 wait 的协程中重新抛出。
     */
    public function wait(?float $timeout = null): array
    {
        if ($this->started) {
            throw new LogicException('Parallel can only be awaited once');
        }
        $this->started = true;
        $count = count($this->tasks);
        if (!$count) {
            return [];
        }

        $deadline = $timeout > 0 ? hrtime(true) + $timeout * 1e9 : null;
        $keys = array_keys($this->tasks);
        $done = new Channel(min($count, $this->concurrency));
        $next = $running = 0;
        $results = [];
        try {
            while ($next < $count || $running > 0) {
                // 优先收取完成通知，避免同步执行的下一项任务拖延结果或异常。
                $remaining = -1;
                if ($done->isEmpty()) {
                    $remaining = $deadline === null ? -1 : ($deadline - hrtime(true)) / 1e9;
                    if ($deadline !== null && $remaining <= 0) {
                        $this->timedOut = true;
                        break;
                    }
                    if ($next < $count && $running < $this->concurrency) {
                        $key = $keys[$next++];
                        $this->dispatch($key, $done);
                        ++$running;
                        continue;
                    }
                }
                $entry = $done->pop($remaining);
                if ($entry === false) {
                    $this->timedOut = $done->errCode === SWOOLE_CHANNEL_TIMEOUT;
                    break;
                }
                --$running;
                [$key, $value, $error, $finished] = $entry;
                if ($deadline !== null && $finished > $deadline) {
                    $this->timedOut = true;
                    break;
                }
                if ($error !== null) {
                    throw $error;
                }
                $results[$key] = $value;
            }
        } finally {
            $done->close();
            $this->tasks = [];
        }

        $ordered = [];
        foreach ($keys as $key) {
            if (array_key_exists($key, $results)) {
                $ordered[$key] = $results[$key];
            }
        }
        return $ordered;
    }

    private function dispatch(int|string $key, Channel $done): void
    {
        $task = $this->tasks[$key];
        unset($this->tasks[$key]);
        $cid = Coroutine::create(static function () use ($task, $key, $done): void {
            $result = $error = null;
            // defer 后进先出，等任务释放资源后再归还并发名额。
            Coroutine::defer(static function () use ($done, $key, &$result, &$error): void {
                $done->push([$key, $result, $error, hrtime(true)]);
            });
            try {
                $result = $task();
            } catch (Throwable $e) {
                $error = $e;
            }
        });
        if ($cid === false) {
            throw new RuntimeException('Cannot start parallel task');
        }
    }
}
