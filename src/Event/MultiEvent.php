<?php

declare(strict_types=1);

namespace EasySwoole\Component\Event;

use EasySwoole\Component\Container\MultiContainer;

class MultiEvent extends MultiContainer
{
    public function set(int|string $key, mixed $item): static|false
    {
        return is_callable($item) ? parent::set($key, $item) : false;
    }

    public function add(int|string $key, mixed $item): static|false
    {
        return is_callable($item) ? parent::add($key, $item) : false;
    }

    public function hook(int|string $event, mixed ...$args): array
    {
        $results = [];
        foreach ($this->get($event) ?? [] as $listener) {
            $results[] = $listener(...$args);
        }
        return $results;
    }
}
