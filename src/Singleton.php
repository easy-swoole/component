<?php

declare(strict_types=1);

namespace EasySwoole\Component;

trait Singleton
{
    public static function getInstance(mixed ...$args): static
    {
        // 继承同一个工厂方法的子类也应各自持有实例。
        static $instances = [];
        return $instances[static::class] ??= new static(...$args);
    }
}
