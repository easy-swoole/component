<?php

declare(strict_types=1);

namespace EasySwoole\Component\Container;

class MultiContainer extends Container
{
    public function set(int|string $key, mixed $item): static|false
    {
        return parent::set($key, [$item]);
    }

    public function add(int|string $key, mixed $item): static|false
    {
        if (!$this->allows($key)) {
            return false;
        }
        $this->items[$key][] = $item;
        return $this;
    }

    public function get(int|string $key): ?array
    {
        return $this->items[$key] ?? null;
    }
}
