<?php

declare(strict_types=1);

namespace EasySwoole\Component\Container;

use Closure;
use EasySwoole\Component\Singleton;
use InvalidArgumentException;
use LogicException;
use ReflectionClass;
use ReflectionNamedType;
use ReflectionParameter;
use Swoole\Coroutine;

class Di
{
    use Singleton;

    private array $values = [];
    /** @var array<int|string, array{callable, bool}> */
    private array $factories = [];
    private array $aliases = [];
    private array $resolving = [];
    private ?Closure $onKeyMiss = null;

    /** 普通 callable 原样返回，类名在首次读取时构造并缓存。 */
    public function set(int|string $key, mixed $obj, mixed ...$arg): void
    {
        if (is_string($obj) && !is_callable($obj) && class_exists($obj)) {
            $this->singleton($key, static fn (self $di) => $di->build($obj, $arg));
            return;
        }
        unset($this->aliases[$key], $this->factories[$key]);
        $this->values[$key] = $obj;
    }

    public function factory(int|string $key, callable $factory): static
    {
        unset($this->aliases[$key], $this->values[$key]);
        $this->factories[$key] = [$factory, false];
        return $this;
    }

    public function singleton(int|string $key, callable $factory): static
    {
        unset($this->aliases[$key], $this->values[$key]);
        $this->factories[$key] = [$factory, true];
        return $this;
    }

    public function alias(int|string $alias, int|string $key): static
    {
        if (array_key_exists($alias, $this->values) || isset($this->factories[$alias])) {
            throw new InvalidArgumentException("Cannot alias an existing service: {$alias}");
        }
        $target = $key;
        do {
            if ((string) $alias === (string) $target) {
                throw new InvalidArgumentException("Circular alias: {$alias}");
            }
            $target = $this->aliases[$target] ?? null;
        } while ($target !== null);
        $this->aliases[$alias] = $key;
        return $this;
    }

    public function deleteAlias(int|string $alias): static
    {
        unset($this->aliases[$alias]);
        return $this;
    }

    public function setOnKeyMiss(callable $call): static
    {
        $this->onKeyMiss = $call(...);
        return $this;
    }

    public function delete(int|string $key): static
    {
        unset($this->values[$key], $this->factories[$key], $this->aliases[$key]);
        return $this;
    }

    public function clear(): static
    {
        $this->values = $this->factories = $this->aliases = [];
        $this->onKeyMiss = null;
        return $this;
    }

    public function get(int|string $key): mixed
    {
        return $this->resolve($key);
    }

    private function resolve(int|string $key, ?ReflectionParameter $parameter = null): mixed
    {
        while (isset($this->aliases[$key])) {
            $key = $this->aliases[$key];
        }
        if (array_key_exists($key, $this->values)) {
            return $this->values[$key];
        }
        if (!isset($this->factories[$key])) {
            $value = $this->onKeyMiss === null ? null : ($this->onKeyMiss)($key);
            if ($parameter === null || $value !== null) {
                return $value;
            }
            if ($parameter->isDefaultValueAvailable()) {
                return $parameter->getDefaultValue();
            }
            if ($parameter->allowsNull()) {
                return null;
            }
            throw new LogicException("Missing constructor dependency: {$key}");
        }

        [$factory, $shared] = $this->factories[$key];
        // 不同协程可并发调用同一个非共享工厂。
        $scope = $shared ? 'shared' : Coroutine::getCid();
        if (isset($this->resolving[$scope][$key])) {
            throw new LogicException("Service is already being resolved: {$key}");
        }
        $this->resolving[$scope][$key] = true;
        try {
            $value = $factory($this);
            if ($shared) {
                $this->values[$key] = $value;
                unset($this->factories[$key]);
            }
            return $value;
        } finally {
            unset($this->resolving[$scope][$key]);
            if (!$this->resolving[$scope]) {
                unset($this->resolving[$scope]);
            }
        }
    }

    private function build(string $class, array $args): object
    {
        if ($args) {
            return new $class(...$args);
        }
        $constructor = (new ReflectionClass($class))->getConstructor();
        foreach ($constructor?->getParameters() ?? [] as $parameter) {
            if ($parameter->isVariadic()) {
                continue;
            }
            $type = $parameter->getType();
            $key = $type instanceof ReflectionNamedType && !$type->isBuiltin()
                ? $type->getName()
                : $parameter->getName();
            $args[] = $this->resolve($key, $parameter);
        }
        return new $class(...$args);
    }
}
