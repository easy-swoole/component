<?php

declare(strict_types=1);

namespace EasySwoole\Component\Tests\Process;

use EasySwoole\Component\Process\Manager;
use PHPUnit\Framework\TestCase;
use Swoole\Process;

final class ManagerTest extends TestCase
{
    private function register(Manager $manager, int $pid, string $group): array
    {
        $table = $manager->getProcessTable();
        self::assertTrue($table->set((string) $pid, [
            'pid' => $pid,
            'name' => "worker-{$pid}",
            'group' => $group,
        ]));
        return $table->get((string) $pid);
    }

    public function testInfoPreservesPidKeysAndSortsByGroupThenPid(): void
    {
        // 使用小 PID 覆盖排序时重排数字键导致记录被覆盖的场景。
        $manager = new class extends Manager {
            public function pidExist(int $pid): bool
            {
                return true;
            }
        };
        $a = $this->register($manager, 12, 'a');
        $b = $this->register($manager, 13, 'b');
        $c = $this->register($manager, 1, 'z');
        $d = $this->register($manager, 8, 'b');

        self::assertSame([1 => $c, 8 => $d, 13 => $b, 12 => $a], $manager->info());
        self::assertSame([8 => $d, 13 => $b], $manager->info('b'));
        self::assertSame([13 => $b], $manager->info('13'));
        self::assertSame([], $manager->info('missing'));
    }

    public function testOnlyNullSelectsAllProcesses(): void
    {
        $manager = new Manager();
        $pid = getmypid();
        $row = $this->register($manager, $pid, 'worker');
        self::assertSame([$pid => $row], $manager->info(null));
        self::assertSame([], $manager->info(0));
        self::assertSame([], $manager->info('0'));
        self::assertSame([], $manager->info(''));

        $row = $this->register($manager, $pid, '');
        self::assertSame([$pid => $row], $manager->info(''));
    }

    public function testKillPreservesPidAndGroupReturnFormats(): void
    {
        $manager = new Manager();
        $pid = getmypid();
        $row = $this->register($manager, $pid, 'worker');
        self::assertTrue($manager->pidExist($pid));
        // 信号 0 仅探测存活状态。
        self::assertSame([$pid => $pid], $manager->kill($pid, 0));
        self::assertSame([$pid => (string) $pid], $manager->kill((string) $pid, 0));
        self::assertSame([$pid => $row], $manager->kill('worker', 0));
        self::assertSame([], $manager->kill('missing', 0));
    }

    public function testKillSendsSignalToRegisteredGroup(): void
    {
        $manager = new Manager();
        $child = new Process(static function (): void {
            // 即使没有收到信号，子进程也会自行退出。
            sleep(2);
        });
        $pid = $child->start();
        self::assertIsInt($pid);
        try {
            $row = $this->register($manager, $pid, 'worker');
            self::assertSame([$pid => $row], $manager->kill('worker', SIGTERM));
        } finally {
            $result = Process::wait(true);
        }
        self::assertSame($pid, $result['pid']);
        self::assertSame(SIGTERM, $result['signal']);
    }

    public function testExitedProcessIsRemovedFromInfoAndKillResults(): void
    {
        $manager = new Manager();
        $child = new Process(static function (): void {});
        $pid = $child->start();
        self::assertIsInt($pid);
        self::assertSame($pid, Process::wait(true)['pid']);
        self::assertFalse($manager->pidExist($pid));
        $table = $manager->getProcessTable();

        $this->register($manager, $pid, 'worker');
        self::assertSame([], $manager->info($pid));
        self::assertFalse($table->exist((string) $pid));

        $this->register($manager, $pid, 'worker');
        self::assertSame([], $manager->kill($pid, 0));
        self::assertFalse($table->exist((string) $pid));

        $this->register($manager, $pid, 'worker');
        $live = $this->register($manager, getmypid(), 'worker');
        self::assertSame([getmypid() => $live], $manager->kill('worker', 0));
        self::assertFalse($table->exist((string) $pid));
    }
}
