<?php

declare(strict_types=1);

namespace EasySwoole\Component\Tests\Container;

use EasySwoole\Component\Container\Di;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\TestCase;
use stdClass;

final class DiTest extends TestCase
{
    public function testCallableValueIsNotAFactory(): void
    {
        $di = new Di();
        $callback = static fn () => new stdClass();
        $di->set('callback', $callback);
        $di->factory('factory', $callback)->singleton('shared', $callback);
        self::assertSame($callback, $di->get('callback'));
        self::assertNotSame($di->get('factory'), $di->get('factory'));
        self::assertSame($di->get('shared'), $di->get('shared'));
        $di->set('shared', null);
        $di->setOnKeyMiss(static fn ($key) => "missing $key");
        self::assertNull($di->get('shared'));
        self::assertSame('missing shared', $di->delete('shared')->get('shared'));
    }

    public function testConstructorInjectionAndExplicitArguments(): void
    {
        $di = new Di();
        $di->set(stdClass::class, stdClass::class);
        $di->set('port', 9000);
        $di->set('client', Client::class);
        $client = $di->get('client');
        self::assertSame($client, $di->get('client'));
        self::assertSame($di->get(stdClass::class), $client->dependency);
        self::assertSame(9000, $client->port);
        self::assertSame('localhost', $client->host);
        $di->set('client', Client::class, new stdClass(), 'socket', 'remote');
        self::assertSame('socket', $di->get('client')->port);
        self::assertSame('remote', $di->get('client')->host);
    }

    public function testExplicitNullDependencyDoesNotUseParameterDefault(): void
    {
        $di = new Di();
        $di->set(stdClass::class, new stdClass());
        $di->set('port', 80);
        $di->factory('hostname', static fn () => null)->alias('host', 'hostname');
        $di->set('client', Client::class);
        self::assertNull($di->get('client')->host);
    }

    public function testMissingDependencyCanBeRegisteredAfterFailure(): void
    {
        $di = new Di();
        $di->set('client', Client::class);
        try {
            $di->get('client');
            self::fail('Missing dependency was accepted');
        } catch (LogicException $error) {
            self::assertStringContainsString(stdClass::class, $error->getMessage());
        }
        $di->set(stdClass::class, new stdClass());
        $di->set('port', 42);
        self::assertInstanceOf(Client::class, $di->get('client'));
    }

    public function testClearResetsAliasesAndMissHandler(): void
    {
        $di = new Di();
        $di->alias('alias', 'key')->alias('other', 'alias');
        $di->set('key', 0);
        self::assertSame(0, $di->get('other'));
        $di->setOnKeyMiss(static fn () => 'fallback')->clear();
        $di->set('key', 1);
        self::assertNull($di->get('alias'));
        self::assertNull($di->get('unknown'));
    }

    public function testCircularAliasIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new Di())->alias('a', 'b')->alias('b', 'a');
    }

    public function testRetargetingAnAliasCannotIntroduceACycle(): void
    {
        $di = (new Di())->alias('a', 'original')->alias('b', 'a');
        $this->expectException(InvalidArgumentException::class);
        $di->alias('a', 'b');
    }

    public function testCircularFactoriesFailInsteadOfRecursing(): void
    {
        $di = new Di();
        $di->factory('a', static fn (Di $di) => $di->get('b'));
        $di->singleton('b', static fn (Di $di) => $di->get('a'));
        $this->expectException(LogicException::class);
        $di->get('a');
    }

    public function testNullSingletonIsOnlyBuiltOnce(): void
    {
        $calls = 0;
        $di = new Di();
        $di->singleton('empty', static function () use (&$calls) {
            ++$calls;
            return null;
        });
        self::assertNull($di->get('empty'));
        self::assertNull($di->get('empty'));
        self::assertSame(1, $calls);
    }
}

final class Client
{
    public function __construct(
        public stdClass $dependency,
        public int|string $port,
        public ?string $host = 'localhost',
    ) {
    }
}
