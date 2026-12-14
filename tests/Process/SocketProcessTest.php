<?php

declare(strict_types=1);

namespace EasySwoole\Component\Tests\Process;

use EasySwoole\Component\Process\Socket\AbstractUnixProcess;
use EasySwoole\Component\Process\Socket\UnixProcessConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Swoole\Coroutine;
use Swoole\Coroutine\Socket;

final class SocketProcessTest extends TestCase
{
    private function listener(bool $async): ProbeListener
    {
        $config = new UnixProcessConfig();
        $config->setSocketFile(sys_get_temp_dir() . '/es-' . bin2hex(random_bytes(5)) . '.sock');
        $config->setAsyncCallback($async);
        return new ProbeListener($config);
    }

    public function testShutdownBeforeBind(): void
    {
        $process = $this->listener(false);
        $process->onShutDown();
        self::assertTrue($process->stopped());
    }

    public static function dispatchModes(): array
    {
        return ['serial' => [false], 'async' => [true]];
    }

    #[DataProvider('dispatchModes')]
    public function testReadyBeforeDispatchAndExceptionReceivesOriginalClient(bool $async): void
    {
        $process = $this->listener($async);
        Coroutine\run(fn () => $process->run(null));
        self::assertSame(['ready', 'accept', 'error'], $process->events);
        self::assertSame($async, $process->acceptCid !== $process->readyCid);
        self::assertSame('callback failed', $process->error->getMessage());
        self::assertSame($process->client, $process->context);
        self::assertFalse($process->client->isClosed());
        $process->client->close();
    }

    public function testTemporaryFailureBacksOffAndRecovers(): void
    {
        $process = $this->listener(false);
        $process->results = [SOCKET_ETIMEDOUT, SOCKET_EAGAIN, SOCKET_EINTR, SOCKET_ECONNABORTED, SOCKET_EMFILE, SOCKET_EBADF];
        Coroutine\run(fn () => $process->run(null));
        self::assertSame(['ready', 'error', 'retry', 'error', 'retry', 'accept', 'error'], $process->events);
        self::assertSame([SOCKET_EMFILE, SOCKET_EBADF, 0], $process->codes);
    }

    public function testExceptionHandlerCanStopAccepting(): void
    {
        $process = $this->listener(false);
        $process->results = [SOCKET_EINVAL];
        Coroutine\run(fn () => $process->run(null));
        self::assertSame(['ready', 'error'], $process->events);
        self::assertSame([SOCKET_EINVAL], $process->codes);
        self::assertTrue($process->stopped());
    }

    #[RunInSeparateProcess]
    public function testCoroutineLimitClosesUndispatchedConnection(): void
    {
        Coroutine::set(['max_coroutine' => 1]);
        $process = $this->listener(true);
        $client = new Socket(AF_UNIX, SOCK_STREAM, 0);
        // 第二次 accept 触发业务主动停止，证明达到协程上限后仍能继续接收。
        $process->results = [$client, SOCKET_EINVAL];
        // Swoole 在达到协程上限时同时产生 warning 和 false。
        Coroutine\run(fn () => @$process->run(null));
        self::assertSame(['ready', 'error'], $process->events);
        self::assertSame([SOCKET_EINVAL], $process->codes);
        self::assertTrue($client->isClosed());
    }
}

final class ProbeListener extends AbstractUnixProcess
{
    public array $events = [];
    public array $results = [];
    public array $codes = [];
    public int $readyCid;
    public int $acceptCid;
    public Socket $client;
    public Socket $context;
    public \Throwable $error;
    private $peer;

    public function stopped(): bool
    {
        return $this->isShutDown;
    }

    protected function onListenReady(): void
    {
        $this->events[] = 'ready';
        $this->readyCid = Coroutine::getCid();
        if ($this->results) {
            $this->socketServer->close();
            $this->socketServer = new ScriptedListener($this->results);
            return;
        }
        $this->peer = stream_socket_client('unix://' . $this->getConfig()->getSocketFile());
    }

    public function onAccept(Socket $socket): void
    {
        $this->events[] = 'accept';
        $this->acceptCid = Coroutine::getCid();
        $this->client = $socket;
        throw new RuntimeException('callback failed');
    }

    protected function onException(\Throwable $throwable, ...$args): void
    {
        $this->events[] = 'error';
        $this->error = $throwable;
        $this->codes[] = $throwable->getCode();
        $this->context = $args[0];
        if (in_array($throwable->getCode(), [SOCKET_EMFILE, SOCKET_EBADF], true)) {
            \Swoole\Timer::after(10, function () {
                $this->events[] = 'retry';
            });
            return;
        }
        $this->isShutDown = true;
    }

    public function onShutDown(): void
    {
        parent::onShutDown();
    }
}

final class ScriptedListener extends Socket
{
    public function __construct(private array $results)
    {
        parent::__construct(AF_UNIX, SOCK_STREAM, 0);
    }

    public function accept(float $timeout = 0): Socket|false
    {
        if ($this->results) {
            $result = array_shift($this->results);
            if ($result instanceof Socket) {
                return $result;
            }
            $this->errCode = $result;
            return false;
        }
        return new Socket(AF_UNIX, SOCK_STREAM, 0);
    }
}
