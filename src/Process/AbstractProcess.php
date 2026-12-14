<?php
/**
 * Created by PhpStorm.
 * User: yf
 * Date: 2018-12-27
 * Time: 01:41
 */

namespace EasySwoole\Component\Process;

use EasySwoole\Component\Timer;
use Swoole\Event;
use Swoole\Process;
use Swoole\Table;

abstract class AbstractProcess
{
    private Process $swooleProcess;
    private Config $config;
    private ?int $heartBeatTimerId = null;
    private bool $pipeEventRegistered = false;
    private bool $shutdownStarted = false;

    public function __construct(...$args)
    {
        $this->config = $this->resolveConfig($args);
        // 必须在创建子进程前初始化共享进程表，否则子进程内新建的 Table 无法被父进程读取。
        Manager::getInstance();
        $this->swooleProcess = new Process(
            [$this, '__start'],
            $this->config->isRedirectStdinStdout(),
            $this->config->getPipeType(),
            $this->config->isEnableCoroutine()
        );
    }

    private function resolveConfig(array $args): Config
    {
        $first = array_shift($args);
        if ($first instanceof Config) {
            return $first;
        }

        // 兼容旧构造参数，0 是有效的无管道模式，false 表示关闭协程。
        $config = new Config();
        $config->setProcessName($first);
        $config->setArg(array_shift($args));
        $config->setRedirectStdinStdout((bool) array_shift($args));
        $config->setPipeType(array_shift($args) ?? Config::PIPE_TYPE_SOCK_DGRAM);
        $config->setEnableCoroutine((bool) (array_shift($args) ?? true));
        return $config;
    }

    public function getProcess(): Process
    {
        return $this->swooleProcess;
    }

    public function addTick(int $ms, callable $call): int
    {
        return Timer::getInstance()->loop($ms, $call);
    }

    public function clearTick(int|string $timerIdOrName): bool
    {
        return Timer::getInstance()->clear($timerIdOrName);
    }

    public function delay(int $ms, callable $call): int
    {
        return Timer::getInstance()->after($ms, $call);
    }

    public function getPid(): ?int
    {
        return $this->swooleProcess->pid ?? null;
    }

    final public function __start(Process $process): void
    {
        $table = Manager::getInstance()->getProcessTable();
        $this->registerProcess($table, $process);
        $this->startHeartbeat($table, $process);
        $this->setProcessTitle($process);
        $this->registerPipeEvent($process);
        $this->registerShutdownHandlers($table, $process);

        try {
            $this->run($this->config->getArg());
        } catch (\Throwable $throwable) {
            $this->onException($throwable, 'run', $process);
        }

        // 协程模式由 Swoole 管理事件循环，重复 wait 在部分版本中会导致崩溃。
        if (!$this->config->isEnableCoroutine()) {
            Event::wait();
        }
    }

    private function registerProcess(Table $table, Process $process): void
    {
        $table->set($process->pid, [
            'pid' => $process->pid,
            'name' => $this->config->getProcessName(),
            'group' => $this->config->getProcessGroup(),
            'startUpTime' => time(),
            'hash' => spl_object_hash($this->getProcess()),
            'customProcess' => 1,
        ]);
    }

    private function startHeartbeat(Table $table, Process $process): void
    {
        $this->heartBeatTimerId = \Swoole\Timer::tick(1000, function () use ($table, $process) {
            $table->set($process->pid, [
                'memoryUsage' => memory_get_usage(),
                'memoryPeakUsage' => memory_get_peak_usage(true),
                'lastHeartBeat' => time(),
            ]);
        });
    }

    private function setProcessTitle(Process $process): void
    {
        foreach (['Darwin', 'CYGWIN', 'WINNT'] as $os) {
            if (str_contains(PHP_OS, $os)) {
                return;
            }
        }
        $name = $this->getProcessName();
        if (!empty($name)) {
            $process->name($name);
        }
    }

    private function registerPipeEvent(Process $process): void
    {
        if ($this->config->getPipeType() === Config::PIPE_TYPE_NONE || $process->pipe < 0) {
            return;
        }

        $this->pipeEventRegistered = Event::add($process->pipe, function () use ($process) {
            try {
                $this->onPipeReadable($process);
            } catch (\Throwable $throwable) {
                $this->onException($throwable, 'pipe_readable', $process);
            }
        }) !== false;
    }

    private function registerShutdownHandlers(Table $table, Process $process): void
    {
        // SIGTERM 的清理顺序固定为：业务信号钩子、关闭钩子、停止事件循环。
        Process::signal(SIGTERM, function () use ($table, $process) {
            try {
                $this->onSigTerm();
            } catch (\Throwable $throwable) {
                $this->onException($throwable, 'sigterm', $process);
            } finally {
                try {
                    $this->shutdown($table, $process);
                } finally {
                    $this->stopEventLoop($process);
                }
            }
        });
        register_shutdown_function(function () use ($table, $process) {
            $this->shutdown($table, $process);
        });
    }

    /**
     * 只注销当前组件注册的事件和心跳，避免误清理业务自行创建的定时器。
     */
    private function stopEventLoop(Process $process): void
    {
        if ($this->pipeEventRegistered) {
            Event::del($process->pipe);
            $this->pipeEventRegistered = false;
        }
        if ($this->heartBeatTimerId !== null) {
            \Swoole\Timer::clear($this->heartBeatTimerId);
            $this->heartBeatTimerId = null;
        }
        Process::signal(SIGTERM, null);
        // 协程模式下需要让 shutdown 唤醒的协程恢复并使 run() 自然返回；
        // 立即退出事件循环会留下休眠协程，进而产生 deadlock 报错。
        if (!$this->config->isEnableCoroutine()) {
            Event::exit();
        }
    }

    /**
     * 执行幂等关闭：删除进程表记录，并保证业务关闭钩子最多执行一次。
     */
    private function shutdown(Table $table, Process $process): void
    {
        if ($this->shutdownStarted) {
            return;
        }
        $this->shutdownStarted = true;
        try {
            $this->onShutDown();
        } catch (\Throwable $throwable) {
            $this->onException($throwable);
        } finally {
            Timer::getInstance()->clearAll();
            $table->del((string) $process->pid);
        }
    }

    public function getArg(): mixed
    {
        return $this->config->getArg();
    }

    public function getProcessName(): ?string
    {
        return $this->config->getProcessName();
    }

    public function getConfig(): Config
    {
        return $this->config;
    }

    protected function onException(\Throwable $throwable, ...$args)
    {
        throw $throwable;
    }

    protected abstract function run($arg);

    protected function onShutDown()
    {

    }

    protected function onSigTerm()
    {

    }

    protected function onPipeReadable(Process $process)
    {
        /*
         * 由于Swoole底层使用了epoll的LT模式，因此swoole_event_add添加的事件监听，
         * 在事件发生后回调函数中必须调用read方法读取socket中的数据，否则底层会持续触发事件回调。
         */
        $process->read();
    }
}
