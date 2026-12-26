<?php

declare(strict_types=1);

namespace EasySwoole\Component\Event;

use EasySwoole\Component\Container\Container;

class Event extends Container
{
    public function set(int|string $key, mixed $item): static|false
    {
        return is_callable($item) ? parent::set($key, $item) : false;
    }

    public function hook(int|string $event, mixed ...$args): mixed
    {
        $listener = $this->get($event);
        return $listener === null ? null : $listener(...$args);
    }
}
