<?php

namespace EasySwoole\Component\Process\Socket;

use EasySwoole\Component\Process\Exception;
use Swoole\Coroutine;
use Swoole\Coroutine\Socket;

/** @internal */
trait SocketProcessTrait
{
    protected bool $isShutDown = false;
    protected Socket $socketServer;

    abstract public function onAccept(Socket $socket);

    protected function onListenReady(): void
    {
    }

    protected function onShutDown(): void
    {
        $this->isShutDown = true;
        // SIGTERM 或启动异常可能发生在监听 Socket 初始化之前。
        if (isset($this->socketServer)) {
            $this->socketServer->shutdown();
        }
    }

    private function acceptLoop(): void
    {
        $this->onListenReady();
        while (!$this->isShutDown) {
            // 短超时保证 SIGTERM 到来后能及时检查退出状态。
            $client = $this->socketServer->accept(0.1);
            if ($client === false) {
                $this->handleAcceptError();
                continue;
            }

            if (!$this->getConfig()->isAsyncCallback()) {
                $this->handleConnection($client);
            } elseif (Coroutine::create($this->handleConnection(...), $client) === false) {
                $client->close();
            }
        }
    }

    private function handleAcceptError(): void
    {
        if ($this->isShutDown) {
            return;
        }

        $code = $this->socketServer->errCode;
        // 超时、系统调用中断和客户端在接收前断开都不影响监听。
        if (in_array($code, [
            SOCKET_ETIMEDOUT,
            SOCKET_EAGAIN,
            SOCKET_EWOULDBLOCK,
            SOCKET_EINTR,
            SOCKET_ECONNABORTED,
        ], true)) {
            return;
        }

        $error = new Exception(static::class . ' accept failed: ' . $this->socketServer->errMsg, $code);
        $this->onException($error, $this->socketServer);
        if ($this->isShutDown) {
            return;
        }

        // 仅在业务处理了异常并允许重试时退避，避免描述符耗尽时空转。
        if (Coroutine::getCid() >= 0) {
            Coroutine::sleep(0.1);
        } else {
            usleep(100_000);
        }
    }

    private function handleConnection(Socket $client): void
    {
        try {
            $this->onAccept($client);
        } catch (\Throwable $throwable) {
            $this->onException($throwable, $client);
        }
    }
}
