<?php

declare(strict_types=1);

namespace EasySwoole\Component\Tests;

use EasySwoole\Component\Singleton;
use PHPUnit\Framework\TestCase;

final class SingletonTest extends TestCase
{
    public function testInstancesAreScopedToConcreteClasses(): void
    {
        $parent = ParentService::getInstance('parent');
        $child = ChildService::getInstance('child');
        self::assertSame($parent, ParentService::getInstance('ignored'));
        self::assertSame($child, ChildService::getInstance());
        self::assertNotSame($parent, $child);
        self::assertSame('parent', $parent->value);
        self::assertSame('child', $child->value);
    }
}

class ParentService
{
    use Singleton;

    public function __construct(public string $value)
    {
    }
}

final class ChildService extends ParentService
{
}
