<?php

namespace EasySwoole\Component\Process\Socket;

use EasySwoole\Component\Process\AbstractProcess;
use EasySwoole\Component\Process\Exception;
use Swoole\Coroutine\Socket;

abstract class AbstractUnixProcess extends AbstractProcess
{
    use SocketProcessTrait;

    public function __construct(UnixProcessConfig $config)
    {
        if (empty($config->getSocketFile())) {
            throw new Exception("socket file is empty at class " . static::class);
        }
        if (!$config->isEnableCoroutine()) {
            $config->setAsyncCallback(false);
        }
        parent::__construct($config);
    }

    public function run($arg)
    {
        $config = $this->getConfig();
        $path = $config->getSocketFile();
        if (file_exists($path)) {
            unlink($path);
        }
        $socketServer = new Socket(AF_UNIX, SOCK_STREAM, 0);
        $socketServer->setOption(SOL_SOCKET, SO_LINGER, $config->getLinger());
        if (!$socketServer->bind($path)) {
            throw new Exception(static::class . " bind {$path} fail case " . $socketServer->errMsg);
        }
        if (!$socketServer->listen(2048)) {
            throw new Exception(static::class . " listen {$path} fail case " . $socketServer->errMsg);
        }

        $this->socketServer = $socketServer;
        $this->acceptLoop();
    }
}
