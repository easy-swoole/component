<?php

declare(strict_types=1);

namespace EasySwoole\Component\SharedMemory;

use EasySwoole\Component\Singleton;
use Swoole\Atomic;
use Swoole\Atomic\Long;

class AtomicManager
{
    use Singleton;

    private array $counters = [];
    private array $longCounters = [];

    public function add(int|string $name, int $int = 0): void
    {
        $this->counters[$name] ??= new Atomic($int);
    }

    public function addLong(int|string $name, int $int = 0): void
    {
        $this->longCounters[$name] ??= new Long($int);
    }

    public function get(int|string $name): ?Atomic
    {
        return $this->counters[$name] ?? null;
    }

    public function getLong(int|string $name): ?Long
    {
        return $this->longCounters[$name] ?? null;
    }
}
