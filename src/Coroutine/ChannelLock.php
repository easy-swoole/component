<?php

declare(strict_types=1);

namespace EasySwoole\Component\Coroutine;

use EasySwoole\Component\Singleton;
use Swoole\Coroutine;
use Swoole\Coroutine\Channel;

class ChannelLock
{
    use Singleton;

    /** @var array<string, Channel> */
    private array $channels = [];
    /** @var array<string, array{cid: int, deferred: bool}> */
    private array $owners = [];

    public function lock(string $lockName, float $timeout = -1): bool
    {
        $cid = Coroutine::getCid();
        if (($this->owners[$lockName]['cid'] ?? null) === $cid) {
            return true;
        }

        $channel = $this->channels[$lockName] ??= new Channel(1);
        if (!$channel->push(true, $timeout)) {
            return false;
        }
        $this->owners[$lockName] = ['cid' => $cid, 'deferred' => false];
        return true;
    }

    public function unlock(string $lockName, float $timeout = -1): bool
    {
        if (($this->owners[$lockName]['cid'] ?? null) !== Coroutine::getCid()) {
            return false;
        }
        // pop 可能立即唤醒下一位持有者，必须先释放旧的归属信息。
        $channel = $this->channels[$lockName];
        unset($this->owners[$lockName]);
        if ($channel->stats()['producer_num'] === 0) {
            unset($this->channels[$lockName]);
        }
        return $channel->pop($timeout) === true;
    }

    public function deferLock(string $lockName, float $timeout = -1): bool
    {
        if (!$this->lock($lockName, $timeout)) {
            return false;
        }
        if (!$this->owners[$lockName]['deferred']) {
            Coroutine::defer(fn () => $this->unlock($lockName));
            $this->owners[$lockName]['deferred'] = true;
        }
        return true;
    }
}
