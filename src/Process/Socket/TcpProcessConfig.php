<?php

namespace EasySwoole\Component\Process\Socket;

use EasySwoole\Component\Process\Config;

class TcpProcessConfig extends Config
{
    use SocketProcessConfigTrait;

    protected string $listenAddress = '0.0.0.0';

    protected ?int $listenPort = null;

    protected bool $asyncCallback = true;

    /** @var array{l_linger: int, l_onoff: int} */
    protected array $linger = ['l_linger' => 0, 'l_onoff' => 0];

    public function getListenAddress(): string
    {
        return $this->listenAddress;
    }

    public function setListenAddress(string $listenAddress): void
    {
        $this->listenAddress = $listenAddress;
    }

    public function getListenPort(): ?int
    {
        return $this->listenPort;
    }

    public function setListenPort(?int $listenPort): void
    {
        $this->listenPort = $listenPort;
    }
}
