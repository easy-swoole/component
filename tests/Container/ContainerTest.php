<?php

declare(strict_types=1);

namespace EasySwoole\Component\Tests\Container;

use EasySwoole\Component\Container\Container;
use EasySwoole\Component\Container\MultiContainer;
use PHPUnit\Framework\TestCase;

final class ContainerTest extends TestCase
{
    public function testWhitelistAndNullDeletion(): void
    {
        $container = new Container(['name', 1]);
        self::assertFalse($container->set('denied', false));
        self::assertSame($container, $container->set('name', null));
        self::assertSame(['name' => null], $container->all());
        self::assertSame($container, $container->delete('name'));
        self::assertSame([], $container->all());
        $container->set(1, false);
        self::assertFalse($container->get(1));
        $container->clear();
        self::assertNull($container->get(1));
    }

    public function testMultiContainerSupportsAppendAndReplace(): void
    {
        $container = new MultiContainer(['key']);
        self::assertFalse($container->set('other', 1));
        self::assertFalse($container->add('other', 1));
        self::assertSame($container, $container->add('key', 1)->add('key', 2));
        self::assertSame([1, 2], $container->get('key'));
        self::assertSame($container, $container->set('key', [3]));
        self::assertSame(['key' => [[3]]], $container->all());
        $container->delete('key');
        self::assertNull($container->get('key'));
    }
}
