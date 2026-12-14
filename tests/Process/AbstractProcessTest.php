<?php

declare(strict_types=1);

namespace EasySwoole\Component\Tests\Process;

use EasySwoole\Component\Process\AbstractProcess;
use EasySwoole\Component\Process\Config;
use EasySwoole\Component\Process\Manager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use RuntimeException;
use Swoole\Atomic;
use Swoole\Coroutine;
use Swoole\Process;

final class AbstractProcessTest extends TestCase
{
    public static function pipeTypes(): array
    {
        return [
            'stream' => [Config::PIPE_TYPE_SOCK_STREAM],
            'datagram' => [Config::PIPE_TYPE_SOCK_DGRAM],
        ];
    }

    public static function coroutineModes(): array
    {
        return [
            'coroutine disabled' => [false],
            'coroutine enabled' => [true],
        ];
    }

    #[DataProvider('pipeTypes')]
    public function testParentAndChildCanCommunicateInBothDirections(int $pipeType): void
    {
        $config = $this->config($pipeType);
        $process = (new EchoProcess($config))->getProcess();
        $pid = $this->start($process);

        try {
            $request = 'ping-' . bin2hex(random_bytes(4));
            self::assertNotFalse($process->write($request));
            self::assertSame('ack:' . $request, $this->readWithTimeout($process));
        } finally {
            $this->terminate($pid);
        }
    }

    public function testPipeTypeNoneStartsAndStopsCleanly(): void
    {
        $config = $this->config(Config::PIPE_TYPE_NONE);
        $process = (new IdleProcess($config))->getProcess();
        $pid = $this->start($process);

        usleep(50_000);
        self::assertTrue(Process::kill($pid, 0));

        $result = $this->terminate($pid);
        self::assertSame(0, $result['code']);
        self::assertSame(0, $result['signal']);
    }

    public function testProcessTableIsSharedAndCleanedOnShutdown(): void
    {
        $config = $this->config(Config::PIPE_TYPE_SOCK_DGRAM);
        $config->setProcessGroup('phpunit');
        $process = (new IdleProcess($config))->getProcess();
        $pid = $this->start($process);

        try {
            $info = $this->waitUntil(function () use ($pid) {
                $row = Manager::getInstance()->getProcessTable()->get((string) $pid);
                return !empty($row['lastHeartBeat']) ? $row : null;
            });
            self::assertIsArray($info);
            self::assertGreaterThanOrEqual($info['startUpTime'], $info['lastHeartBeat']);
            self::assertGreaterThan(0, $info['memoryUsage']);
            self::assertSame('phpunit-process', $info['name']);
            self::assertSame('phpunit', $info['group']);
        } finally {
            $this->terminate($pid);
        }

        $removed = $this->waitUntil(
            fn () => Manager::getInstance()->info($pid) === []
        );
        self::assertTrue($removed);
    }

    public static function restartCases(): array
    {
        return [
            'same name' => ['worker', 'worker', true, true],
            'unnamed workers' => [null, null, true, true],
            'different name' => ['worker', 'other', true, false],
            'framework worker' => ['worker', 'worker', false, false],
        ];
    }

    #[DataProvider('restartCases')]
    public function testRegistrationOnlyRemovesDeadCustomProcessesWithMatchingName(
        ?string $oldName,
        ?string $newName,
        bool $custom,
        bool $shouldRemove
    ): void {
        $config = $this->config(Config::PIPE_TYPE_SOCK_DGRAM);
        $config->setProcessName($oldName);
        $table = Manager::getInstance()->getProcessTable();
        $old = (new EchoProcess($config))->getProcess();
        $oldPid = $this->start($old);
        try {
            $old->write('ready');
            self::assertSame('ack:ready', $this->readWithTimeout($old));
        } finally {
            Process::kill($oldPid, SIGKILL);
            $result = Process::wait(true);
        }
        try {
            self::assertSame(SIGKILL, $result['signal']);
            // 直接读取共享表，避免 Manager::info() 提前清理失效 PID。
            self::assertTrue($table->exist((string) $oldPid));
            if (!$custom) {
                $table->set((string) $oldPid, ['customProcess' => 0]);
            }
            $config->setProcessName($newName);
            $replacement = (new EchoProcess($config))->getProcess();
            $pid = $this->start($replacement);
            try {
                $replacement->write('ready');
                self::assertSame('ack:ready', $this->readWithTimeout($replacement));
                self::assertSame(!$shouldRemove, $table->exist((string) $oldPid));
                self::assertSame($pid, $table->get((string) $pid, 'pid'));
            } finally {
                $this->terminate($pid);
            }
        } finally {
            $table->del((string) $oldPid);
        }
    }

    public function testRegistrationPreservesLiveWorkersWithTheSameName(): void
    {
        $config = $this->config(Config::PIPE_TYPE_SOCK_DGRAM);
        $table = Manager::getInstance()->getProcessTable();
        $first = (new EchoProcess($config))->getProcess();
        $firstPid = $this->start($first);
        try {
            $first->write('first');
            self::assertSame('ack:first', $this->readWithTimeout($first));
            $second = (new EchoProcess($config))->getProcess();
            $secondPid = $this->start($second);
            try {
                $second->write('second');
                self::assertSame('ack:second', $this->readWithTimeout($second));
                self::assertTrue($table->exist((string) $firstPid));
                self::assertTrue($table->exist((string) $secondPid));
            } finally {
                $this->terminate($secondPid);
            }
        } finally {
            $this->terminate($firstPid);
        }
    }

    public function testShutdownHookRunsOnce(): void
    {
        $counter = new Atomic(0);
        $config = $this->config(Config::PIPE_TYPE_NONE);
        $config->setArg($counter);
        $process = (new ShutdownCountingProcess($config))->getProcess();
        $pid = $this->start($process);

        // 等待子进程完成信号处理器注册，避免启动后立即发送 SIGTERM 造成竞态。
        usleep(50_000);
        $this->terminate($pid);

        self::assertSame(1, $counter->get());
    }

    #[DataProvider('coroutineModes')]
    public function testShutdownHookCanCallCoroutineApi(bool $enableCoroutine): void
    {
        $counter = new Atomic(0);
        $config = $this->config(Config::PIPE_TYPE_NONE);
        $config->setEnableCoroutine($enableCoroutine);
        $config->setArg($counter);
        $process = (new CoroutineShutdownProcess($config))->getProcess();
        $pid = $this->start($process);

        // 等待子进程完成信号处理器注册，确保测试覆盖正常关闭路径。
        usleep(50_000);
        $result = $this->terminate($pid);

        self::assertSame(0, $result['code']);
        self::assertSame(0, $result['signal']);
        self::assertSame(1, $counter->get());
    }

    public function testLegacyConstructorPreservesDefaultsAndExplicitFalseValues(): void
    {
        $defaults = (new IdleProcess('legacy', 'arg', null, null, null))->getConfig();
        self::assertSame('legacy', $defaults->getProcessName());
        self::assertSame('arg', $defaults->getArg());
        self::assertFalse($defaults->isRedirectStdinStdout());
        self::assertSame(Config::PIPE_TYPE_SOCK_DGRAM, $defaults->getPipeType());
        self::assertTrue($defaults->isEnableCoroutine());

        $process = new IdleProcess('legacy', 0, false, Config::PIPE_TYPE_NONE, false);
        self::assertSame(0, $process->getArg());
        self::assertSame(Config::PIPE_TYPE_NONE, $process->getConfig()->getPipeType());
        self::assertFalse($process->getConfig()->isEnableCoroutine());
        $config = $this->config(Config::PIPE_TYPE_NONE);
        self::assertSame($config, (new IdleProcess($config))->getConfig());
    }

    #[DataProvider('coroutineModes')]
    public function testSignalFailureStillRunsShutdownOnceAndRemovesTableEntry(bool $enableCoroutine): void
    {
        $config = $this->config(Config::PIPE_TYPE_SOCK_DGRAM);
        $config->setEnableCoroutine($enableCoroutine);
        $order = new Atomic(0);
        $config->setArg($order);
        $process = (new SignalFailureProcess($config))->getProcess();
        $pid = $this->start($process);
        try {
            self::assertSame('ready', $this->readWithTimeout($process));
        } finally {
            $result = $this->terminate($pid);
        }
        self::assertSame(0, $result['code']);
        self::assertSame(0, $result['signal']);
        self::assertSame(123, $order->get());
        self::assertFalse(Manager::getInstance()->getProcessTable()->exist((string) $pid));
    }

    #[DataProvider('coroutineModes')]
    public function testRepeatedSigtermCannotInterruptShutdownHooks(bool $enableCoroutine): void
    {
        $config = $this->config(Config::PIPE_TYPE_SOCK_DGRAM);
        $config->setEnableCoroutine($enableCoroutine);
        $order = new Atomic(0);
        $config->setArg($order);
        $process = (new RepeatedSignalProcess($config))->getProcess();
        $this->assertCleanExit($this->start($process));
        self::assertSame(1234, $order->get());
    }

    public function testPhpExitRunsOnlyShutdownHook(): void
    {
        $config = $this->config(Config::PIPE_TYPE_NONE);
        $order = new Atomic(0);
        $config->setArg($order);
        $pid = $this->start((new PhpExitProcess($config))->getProcess());
        $this->assertCleanExit($pid);
        self::assertSame(1, $order->get());
    }

    public function testLifecycleEntryPointCannotBeOverridden(): void
    {
        self::assertTrue((new ReflectionMethod(AbstractProcess::class, '__start'))->isFinal());
    }

    public function testClearTickReturnsBoolean(): void
    {
        $process = new IdleProcess($this->config(Config::PIPE_TYPE_NONE));
        \Swoole\Coroutine\run(function () use ($process): void {
            $timerId = $process->addTick(10_000, static function (): void {});
            self::assertTrue($process->clearTick($timerId));
            self::assertFalse($process->clearTick($timerId));
        });
    }

    private function config(int $pipeType): Config
    {
        $config = new Config();
        $config->setProcessName('phpunit-process');
        $config->setPipeType($pipeType);
        $config->setEnableCoroutine(false);
        return $config;
    }

    private function start(Process $process): int
    {
        $pid = $process->start();
        self::assertIsInt($pid);
        self::assertGreaterThan(0, $pid);
        return $pid;
    }

    private function readWithTimeout(Process $process, float $timeout = 2.0): string
    {
        $process->setBlocking(false);
        $deadline = microtime(true) + $timeout;
        do {
            $data = $process->read();
            if (is_string($data) && $data !== '') {
                return $data;
            }
            usleep(10_000);
        } while (microtime(true) < $deadline);

        throw new RuntimeException('等待子进程响应超时');
    }

    private function assertCleanExit(int $pid): void
    {
        $result = $this->waitUntil(static fn () => Process::wait(false));
        if (!$result) {
            Process::kill($pid, SIGKILL);
            Process::wait(true);
            self::fail('子进程未在限定时间内退出');
        }
        self::assertSame($pid, $result['pid']);
        self::assertSame(0, $result['code']);
        self::assertSame(0, $result['signal']);
        self::assertFalse(Manager::getInstance()->getProcessTable()->exist((string) $pid));
    }

    private function terminate(int $pid): array
    {
        if (Process::kill($pid, 0)) {
            Process::kill($pid, SIGTERM);
        }

        $result = Process::wait(true);
        self::assertIsArray($result);
        self::assertSame($pid, $result['pid']);
        return $result;
    }

    private function waitUntil(callable $condition, float $timeout = 2.0): mixed
    {
        $deadline = microtime(true) + $timeout;
        do {
            $result = $condition();
            if ($result) {
                return $result;
            }
            usleep(10_000);
        } while (microtime(true) < $deadline);

        return false;
    }
}

final class EchoProcess extends AbstractProcess
{
    protected function run($arg): void {}

    protected function onPipeReadable(Process $process): void
    {
        $process->write('ack:' . $process->read());
    }
}

class IdleProcess extends AbstractProcess
{
    protected function run($arg): void {}
}

final class ShutdownCountingProcess extends IdleProcess
{
    protected function onShutDown(): void
    {
        $this->getArg()->add(1);
    }
}

final class CoroutineShutdownProcess extends IdleProcess
{
    protected function onShutDown(): void
    {
        if (Coroutine::getCid() < 0) {
            throw new RuntimeException('关闭钩子未运行在协程上下文中');
        }

        Coroutine::sleep(0.01);
        $this->getArg()->add(1);
    }
}

final class SignalFailureProcess extends AbstractProcess
{
    protected function run($arg): void
    {
        $this->getProcess()->write('ready');
    }

    protected function onSigTerm(): void
    {
        $this->getArg()->set(1);
        throw new RuntimeException('signal failure');
    }

    protected function onException(\Throwable $throwable, ...$args): void
    {
        if ($throwable->getMessage() !== 'signal failure' || $args !== ['sigterm', $this->getProcess()]) {
            throw $throwable;
        }
        $this->getArg()->set($this->getArg()->get() * 10 + 2);
    }

    protected function onShutDown(): void
    {
        $this->getArg()->set($this->getArg()->get() * 10 + 3);
    }
}

final class RepeatedSignalProcess extends AbstractProcess
{
    protected function run($arg): void
    {
        $this->delay(1, static fn () => Process::kill(getmypid(), SIGTERM));
    }

    protected function onSigTerm(): void
    {
        $this->record(1);
        // 只在首次进入时触发重入，避免有缺陷的实现无限递归。
        if ($this->getArg()->get() === 1) {
            Process::kill(getmypid(), SIGTERM);
            Coroutine::sleep(0.05);
        }
        $this->record(2);
    }

    protected function onShutDown(): void
    {
        $this->record(3);
        Process::kill(getmypid(), SIGTERM);
        Coroutine::sleep(0.05);
        $this->record(4);
    }

    private function record(int $step): void
    {
        $order = $this->getArg();
        $order->set($order->get() * 10 + $step);
    }
}

final class PhpExitProcess extends AbstractProcess
{
    protected function run($arg): void
    {
        // 释放事件源，让 PHP 自然退出并执行注册的 shutdown 回调。
        \Swoole\Timer::clearAll();
        Process::signal(SIGTERM, null);
    }

    protected function onSigTerm(): void
    {
        $this->getArg()->add(10);
    }

    protected function onShutDown(): void
    {
        $this->getArg()->add(1);
    }
}
