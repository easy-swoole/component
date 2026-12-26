<?php

declare(strict_types=1);

namespace EasySwoole\Component\Container;

class Container
{
    protected array $items = [];

    public function __construct(private readonly ?array $allowKeys = null)
    {
    }

    protected function allows(int|string $key): bool
    {
        return $this->allowKeys === null || in_array($key, $this->allowKeys, true);
    }

    public function set(int|string $key, mixed $item): static|false
    {
        if (!$this->allows($key)) {
            return false;
        }
        $this->items[$key] = $item;
        return $this;
    }

    public function get(int|string $key): mixed
    {
        return $this->items[$key] ?? null;
    }

    public function delete(int|string $key): static
    {
        unset($this->items[$key]);
        return $this;
    }

    public function clear(): void
    {
        $this->items = [];
    }

    public function all(): array
    {
        return $this->items;
    }
}
