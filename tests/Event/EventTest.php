<?php

declare(strict_types=1);

namespace EasySwoole\Component\Tests\Event;

use EasySwoole\Component\Event\Event;
use EasySwoole\Component\Event\MultiEvent;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class EventTest extends TestCase
{
    public function testSingleListenerCanBeReplaced(): void
    {
        $event = new Event(['send']);
        self::assertFalse($event->set('get', strlen(...)));
        self::assertFalse($event->set('send', 42));
        self::assertNull($event->hook('send'));
        self::assertSame($event, $event->set('send', 'strlen'));
        self::assertSame(3, $event->hook('send', 'abc'));
        $event->set('send', static fn () => false);
        self::assertFalse($event->hook('send'));
    }

    public function testMultiEventPreservesOrderAndReturnValues(): void
    {
        $event = new MultiEvent(['send']);
        self::assertFalse($event->add('send', null));
        self::assertFalse($event->set('send', null));
        self::assertSame([], $event->hook('send'));
        self::assertSame($event, $event->add('send', static fn ($n) => $n * 2));
        self::assertSame($event, $event->add('send', static fn ($n) => $n * 3));
        self::assertSame([4, 6], $event->hook('send', 2));
        self::assertSame($event, $event->set('send', static fn () => null));
        self::assertSame([null], $event->hook('send'));
    }

    public function testListenerFailurePropagates(): void
    {
        $event = new MultiEvent();
        $event->add('send', static fn () => throw new RuntimeException('failed'));
        $this->expectExceptionMessage('failed');
        $event->hook('send');
    }
}
