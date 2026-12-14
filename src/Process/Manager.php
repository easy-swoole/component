<?php


namespace EasySwoole\Component\Process;

use EasySwoole\Component\Singleton;
use Swoole\Process;
use Swoole\Server;
use Swoole\Table;

class Manager
{
    use Singleton;

    /** @var AbstractProcess[] $processList */
    protected array $processList = [];
    protected Table $table;


    public function __construct()
    {
        $this->table = new Table(2048);
        $this->table->column('pid', Table::TYPE_INT, 8);
        $this->table->column('name', Table::TYPE_STRING, 64);
        $this->table->column('group', Table::TYPE_STRING, 64);
        $this->table->column('memoryUsage', Table::TYPE_INT, 8);
        $this->table->column('memoryPeakUsage', Table::TYPE_INT, 8);
        $this->table->column('startUpTime', Table::TYPE_INT, 8);
        $this->table->column('lastHeartBeat', Table::TYPE_INT, 8);
        $this->table->column('hash', Table::TYPE_STRING, 32);
        $this->table->column('customProcess', Table::TYPE_INT, 1);
        $this->table->create();
    }

    public function getProcessTable(): Table
    {
        return $this->table;
    }

    public function kill(int|string $pidOrGroupName, int $sig = SIGTERM): array
    {
        $list = $this->findProcesses($pidOrGroupName);
        // 按 PID 操作保留原始参数类型，按组操作返回完整记录。
        if ($list && is_numeric($pidOrGroupName)) {
            $list[$pidOrGroupName] = $pidOrGroupName;
        }

        $list = $this->clearPid($list);
        foreach ($list as $pid => $value) {
            Process::kill($pid, $sig);
        }
        return $list;
    }

    public function info(int|string|null $pidOrGroupName = null): array
    {
        $list = $this->clearPid($this->findProcesses($pidOrGroupName));
        if (count($list) > 1) {
            uasort($list, static function (array $a, array $b): int {
                return ($b['group'] <=> $a['group']) ?: ($a['pid'] <=> $b['pid']);
            });
        }
        return $list;
    }

    private function findProcesses(int|string|null $pidOrGroupName): array
    {
        if (is_numeric($pidOrGroupName)) {
            $info = $this->table->get((string) $pidOrGroupName);
            return $info ? [$pidOrGroupName => $info] : [];
        }

        $list = [];
        foreach ($this->table as $pid => $info) {
            if ($pidOrGroupName === null || $info['group'] === $pidOrGroupName) {
                $list[$pid] = $info;
            }
        }
        return $list;
    }

    public function addProcess(AbstractProcess $process): Manager
    {
        $this->processList[] = $process;
        return $this;
    }

    public function attachToServer(Server $server):void
    {
        foreach ($this->processList as $process) {
            $server->addProcess($process->getProcess());
        }
    }

    public function pidExist(int $pid): bool
    {
        if (Process::kill($pid, 0)) {
            return true;
        }

        // 只在 ESRCH 时判定 PID 失效，权限不足等探测错误不能作为删除依据。
        // ext-pcntl 为可选依赖，Linux 和 macOS 的 ESRCH 均为 3。
        $errno = swoole_errno();
        return $errno !== (defined('PCNTL_ESRCH') ? PCNTL_ESRCH : 3);
    }

    protected function clearPid(array $list):array
    {
        foreach ($list as $pid => $value) {
            if (!$this->pidExist($pid)) {
                $this->table->del($pid);
                unset($list[$pid]);
            }
        }
        return $list;
    }
}
