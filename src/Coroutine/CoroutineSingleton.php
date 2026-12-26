<?php

declare(strict_types=1);

namespace EasySwoole\Component\Coroutine;

use Swoole\Coroutine;

trait CoroutineSingleton
{
    private static array $processInstances = [];

    public static function getInstance(mixed ...$args): static
    {
        $context = Coroutine::getContext();
        if ($context === null) {
            return self::$processInstances[static::class] ??= new static(...$args);
        }
        return $context[__TRAIT__ . ':' . static::class] ??= new static(...$args);
    }

    public function destroy(?int $cid = null): void
    {
        $cid ??= Coroutine::getCid();
        if ($cid < 0) {
            unset(self::$processInstances[static::class]);
            return;
        }
        $context = Coroutine::getContext($cid);
        if ($context !== null) {
            unset($context[__TRAIT__ . ':' . static::class]);
        }
    }
}
