<?php

declare(strict_types=1);

namespace EasySwoole\Component\Tests\Coroutine;

use EasySwoole\Component\Coroutine\Context;
use LogicException;
use PHPUnit\Framework\TestCase;
use stdClass;
use Swoole\Coroutine;
use Swoole\Coroutine\Channel;
use WeakReference;

final class ContextTest extends TestCase
{
    public function testAccessByCidAndAutomaticRelease(): void
    {
        $context = new Context();
        Coroutine\run(static function () use ($context, &$values, &$reference) {
            $context->set('id', 'root');
            $gate = new Channel(1);
            $cid = Coroutine::create(static function () use ($context, $gate, &$values) {
                $values[] = $context->get('id');
                $context->set('id', 'child');
                $gate->pop();
                $values[] = $context->get('id');
            });
            $values[] = $context->get('id', $cid);
            $object = new stdClass();
            $reference = WeakReference::create($object);
            $context->set('id', 'updated', $cid)->set('object', $object, $cid);
            unset($object);
            $gate->push(true);
            $values[] = $context->get('id');
            $values[] = $context->getContextArray($cid);
            $values[] = $reference->get();
        });
        self::assertSame([null, 'child', 'updated', 'root', null, null], $values);
        self::assertNull($reference->get());
    }

    public function testDestroyOnlyAffectsOwnedContext(): void
    {
        Coroutine\run(static function () use (&$values) {
            $native = Coroutine::getContext();
            $native['foreign'] = 'kept';
            $context = new Context();
            $other = new Context();
            $other->set(0, false);
            $context->set('nullable', null);
            $values[] = $context->unset('nullable');
            $values[] = $context->unset('nullable');
            $context->set('id', 1)->destroy();
            $values[] = $context->getContextArray();
            $context->set('id', 2);
            Coroutine::create(static fn () => $context->destroyAll());
            $values[] = $context->get('id');
            $values[] = $other->get(0);
            $values[] = $native['foreign'];
        });
        self::assertSame([true, false, null, null, false, 'kept'], $values);
    }

    public function testWritingWithoutAnActiveCoroutineFails(): void
    {
        $this->expectException(LogicException::class);
        (new Context())->set('id', 1);
    }
}
