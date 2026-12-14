<?php

namespace EasySwoole\Component\Process\Socket;

use EasySwoole\Component\Process\AbstractProcess;
use EasySwoole\Component\Process\Exception;
use Swoole\Coroutine\Socket;

abstract class AbstractTcpProcess extends AbstractProcess
{
    use SocketProcessTrait;

    public function __construct(TcpProcessConfig $config)
    {
        if (empty($config->getListenPort())) {
            throw new Exception("listen port empty at class " . static::class);
        }
        if (!$config->isEnableCoroutine()) {
            $config->setAsyncCallback(false);
        }
        parent::__construct($config);
    }

    public function run($arg)
    {
        $config = $this->getConfig();
        $address = $config->getListenAddress();
        $port = $config->getListenPort();
        $socketServer = new Socket(AF_INET, SOCK_STREAM, 0);
        $socketServer->setOption(SOL_SOCKET, SO_REUSEPORT, true);
        $socketServer->setOption(SOL_SOCKET, SO_REUSEADDR, true);
        $socketServer->setOption(SOL_SOCKET, SO_LINGER, $config->getLinger());
        if (!$socketServer->bind($address, $port)) {
            throw new Exception(static::class . " bind {$address}:{$port} fail case " . $socketServer->errMsg);
        }
        if (!$socketServer->listen(2048)) {
            throw new Exception(static::class . " listen {$address}:{$port} fail case " . $socketServer->errMsg);
        }

        $this->socketServer = $socketServer;
        $this->acceptLoop();
    }
}
