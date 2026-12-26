<?php

declare(strict_types=1);

namespace EasySwoole\Component;

use RuntimeException;
use Swoole\Timer as SwooleTimer;

/** 由当前实例创建的定时器应通过同一实例清理。 */
class Timer
{
    use Singleton;

    /** @var array<int, int|string|null> 定时器 ID => 名称 */
    private array $timers = [];
    /** @var array<int|string, int> 名称 => 定时器 ID */
    private array $names = [];

    public function loop(int $ms, callable $callback, int|string|null $name = null, mixed ...$params): int
    {
        $id = SwooleTimer::tick($ms, $callback, ...$params);
        if ($id === false) {
            throw new RuntimeException('Cannot start repeating timer');
        }
        if ($name !== null) {
            $this->clearByName($name);
            $this->names[$name] = $id;
        }
        $this->timers[$id] = $name;
        return $id;
    }

    public function after(int $ms, callable $callback, mixed ...$params): int
    {
        $id = SwooleTimer::after($ms, function () use (&$id, $callback, $params): void {
            unset($this->timers[$id]);
            $callback(...$params);
        });
        if ($id === false) {
            throw new RuntimeException('Cannot start delayed timer');
        }
        $this->timers[$id] = null;
        return $id;
    }

    /** 整数按 ID 清理，字符串（含数字字符串）按名称清理。 */
    public function clear(int|string $timerIdOrName): bool
    {
        if (is_string($timerIdOrName)) {
            return $this->clearByName($timerIdOrName);
        }
        if (!array_key_exists($timerIdOrName, $this->timers)) {
            return false;
        }
        $name = $this->timers[$timerIdOrName];
        if ($name !== null) {
            unset($this->names[$name]);
        }
        unset($this->timers[$timerIdOrName]);
        return SwooleTimer::clear($timerIdOrName);
    }

    public function clearByName(int|string $name): bool
    {
        return isset($this->names[$name]) && $this->clear($this->names[$name]);
    }

    public function clearAll(): bool
    {
        $success = true;
        foreach ($this->list() as $id) {
            if (!$this->clear($id)) {
                $success = false;
            }
        }
        return $success;
    }

    /** @return list<int> */
    public function list(): array
    {
        return array_keys($this->timers);
    }
}
