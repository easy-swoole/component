<?php

declare(strict_types=1);

namespace EasySwoole\Component\Tests\SharedMemory;

use EasySwoole\Component\SharedMemory\AtomicManager;
use EasySwoole\Component\SharedMemory\TableManager;
use PHPUnit\Framework\TestCase;
use Swoole\Process;
use Swoole\Table;

final class ManagerTest extends TestCase
{
    public function testNamedResourcesAreSharedAcrossFork(): void
    {
        $tables = new TableManager();
        $atoms = new AtomicManager();
        $tables->add('users', ['score' => ['type' => Table::TYPE_INT]]);
        $atoms->add('count', 1);
        $atoms->addLong('count', 2);
        $atoms->add('count', 99);
        $child = new Process(static function () use ($tables, $atoms) {
            $atoms->get('count')->add(1);
            $atoms->getLong('count')->add(2);
            $tables->get('users')->set('alice', ['score' => 42]);
        });

        $pid = $child->start();
        self::assertIsInt($pid);
        $result = Process::wait();
        self::assertSame($pid, $result['pid']);
        self::assertSame(0, $result['code']);
        self::assertSame(2, $atoms->get('count')->get());
        self::assertSame(4, $atoms->getLong('count')->get());
        $tables->add('users', []);
        self::assertSame(42, $tables->get('users')->get('alice', 'score'));
        $tables->del('users');
        self::assertNull($tables->get('users'));
        self::assertNull($atoms->get('missing'));
    }
}
