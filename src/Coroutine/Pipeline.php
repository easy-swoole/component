<?php

declare(strict_types=1);

namespace EasySwoole\Component\Coroutine;

use Closure;
use InvalidArgumentException;
use LogicException;
use RuntimeException;
use Swoole\Coroutine;
use Swoole\Coroutine\Channel;
use Swoole\Coroutine\WaitGroup;
use Throwable;

/** 一个生产者、一个有界队列和固定数量的消费者。 */
final class Pipeline
{
    private const YIELD_INTERVAL_NS = 10_000_000;

    private ?Closure $producer = null;
    private ?Closure $consumer = null;
    private ?Channel $queue = null;
    private ?float $deadline = null;
    private bool $stopped = false;
    private ?Throwable $failure = null;

    public function __construct(
        private readonly int $concurrency = 16,
        private readonly int $capacity = 1024,
    ) {
        if ($concurrency < 1 || $capacity < 1) {
            throw new InvalidArgumentException('Concurrency and capacity must be positive');
        }
    }

    /** 返回 null 表示生产结束，false、0 和空字符串均可作为任务。 */
    public function producer(callable $producer): self
    {
        $this->ensureNotStarted();
        $this->producer = $producer(...);
        return $this;
    }

    public function consumer(callable $consumer): self
    {
        $this->ensureNotStarted();
        $this->consumer = $consumer(...);
        return $this;
    }

    private function ensureNotStarted(): void
    {
        if ($this->queue !== null) {
            throw new LogicException('Pipeline has already started');
        }
    }

    /** 超时或中断返回 false，已进入业务回调的任务不会被强制终止。 */
    public function run(?float $timeout = null): bool
    {
        $this->ensureNotStarted();
        if (!$this->producer || !$this->consumer) {
            throw new LogicException('Both producer and consumer are required');
        }

        $this->deadline = $timeout > 0 ? hrtime(true) + $timeout * 1e9 : null;
        $this->queue = new Channel($this->capacity);
        $workers = new WaitGroup();
        try {
            for ($i = 0; $i < $this->concurrency; ++$i) {
                $this->startWorker($workers, $this->consume(...));
            }
            $this->startWorker($workers, $this->produce(...));
        } catch (Throwable $error) {
            $this->interrupt();
            throw $error;
        }

        if ($this->deadline === null) {
            $completed = $workers->wait();
        } else {
            // 阻塞回调可能让 done() 比超时定时器先唤醒等待者，返回前再核对截止时间。
            $remaining = ($this->deadline - hrtime(true)) / 1e9;
            $completed = $remaining > 0 && $workers->wait($remaining) && !$this->expired();
        }
        if (!$completed) {
            $this->interrupt();
        }
        if ($this->failure !== null) {
            throw $this->failure;
        }
        return !$this->stopped;
    }

    private function expired(): bool
    {
        return $this->deadline !== null && hrtime(true) >= $this->deadline;
    }

    private function startWorker(WaitGroup $workers, Closure $work): void
    {
        $workers->add();
        $cid = Coroutine::create(function () use ($workers, $work): void {
            // 生产者和消费者各自的业务 defer 执行完再通知等待者。
            Coroutine::defer(static fn () => $workers->done());
            try {
                $work();
            } catch (Throwable $error) {
                $this->failure ??= $error;
                $this->interrupt();
            }
        });
        if ($cid === false) {
            $workers->done();
            throw new RuntimeException('Cannot start pipeline worker');
        }
    }

    private function produce(): void
    {
        $yieldAt = hrtime(true) + self::YIELD_INTERVAL_NS;
        while (!$this->stopped && !$this->expired()) {
            // 生产、消费都不阻塞时，Channel 可直接交接任务。每 10ms 让事件循环处理定时器和中断。
            if (hrtime(true) >= $yieldAt) {
                Coroutine::sleep(0.001);
                $yieldAt = hrtime(true) + self::YIELD_INTERVAL_NS;
                continue;
            }
            $job = ($this->producer)();
            if ($job === null) {
                // 关闭写端后，消费者仍可取完队列里剩余的任务。
                $this->queue->close();
                return;
            }
            if (!$this->queue->push($job)) {
                return;
            }
        }
    }

    private function consume(): void
    {
        while (true) {
            $job = $this->queue->pop();
            if ($this->queue->errCode !== SWOOLE_CHANNEL_OK || $this->stopped || $this->expired()) {
                return;
            }
            ($this->consumer)($job);
        }
    }

    public function interrupt(): void
    {
        if (!$this->stopped && $this->queue !== null) {
            $this->stopped = true;
            $this->queue->close();
            while (!$this->queue->isEmpty()) {
                $this->queue->pop();
            }
        }
    }
}
