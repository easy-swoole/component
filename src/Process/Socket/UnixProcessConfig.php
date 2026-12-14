<?php

namespace EasySwoole\Component\Process\Socket;

use EasySwoole\Component\Process\Config;

class UnixProcessConfig extends Config
{
    use SocketProcessConfigTrait;

    protected ?string $socketFile = null;

    protected bool $asyncCallback = true;

    /** @var array{l_linger: int, l_onoff: int} */
    protected array $linger = ['l_linger' => 0, 'l_onoff' => 0];

    public function getSocketFile(): ?string
    {
        return $this->socketFile;
    }

    public function setSocketFile(?string $socketFile): void
    {
        $this->socketFile = $socketFile;
    }
}
