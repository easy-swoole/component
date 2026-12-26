<?php

declare(strict_types=1);

namespace EasySwoole\Component\Coroutine;

use EasySwoole\Component\Singleton;
use LogicException;
use Swoole\Coroutine;
use WeakMap;

class Context
{
    use Singleton;

    /** @var WeakMap<Coroutine\Context, array> */
    private WeakMap $data;

    public function __construct()
    {
        $this->data = new WeakMap();
    }

    public function set(int|string $key, mixed $value, ?int $cid = null): static
    {
        $context = Coroutine::getContext($cid ?? 0);
        if ($context === null) {
            throw new LogicException('Cannot write to an inactive coroutine');
        }
        $this->data[$context] ??= [];
        $this->data[$context][$key] = $value;
        return $this;
    }

    public function get(int|string $key, ?int $cid = null): mixed
    {
        return $this->getContextArray($cid)[$key] ?? null;
    }

    public function unset(int|string $key, ?int $cid = null): bool
    {
        $context = Coroutine::getContext($cid ?? 0);
        if ($context === null || !array_key_exists($key, $this->data[$context] ?? [])) {
            return false;
        }
        $values = &$this->data[$context];
        unset($values[$key]);
        return true;
    }

    public function getContextArray(?int $cid = null): ?array
    {
        $context = Coroutine::getContext($cid ?? 0);
        return $context === null ? null : ($this->data[$context] ?? null);
    }

    public function destroy(?int $cid = null): void
    {
        $context = Coroutine::getContext($cid ?? 0);
        if ($context !== null) {
            unset($this->data[$context]);
        }
    }

    public function destroyAll(): void
    {
        $this->data = new WeakMap();
    }
}
