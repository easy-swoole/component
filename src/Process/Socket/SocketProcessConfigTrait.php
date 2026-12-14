<?php

namespace EasySwoole\Component\Process\Socket;

/** @internal */
trait SocketProcessConfigTrait
{
    /**
     * @return array{l_linger: int, l_onoff: int}
     */
    public function getLinger(): array
    {
        return $this->linger;
    }

    /**
     * @param array{l_linger: int, l_onoff: int} $linger
     */
    public function setLinger(array $linger): void
    {
        $this->linger = $linger;
    }

    public function isAsyncCallback(): bool
    {
        return $this->asyncCallback;
    }

    public function setAsyncCallback(bool $asyncCallback): void
    {
        $this->asyncCallback = $asyncCallback;
    }
}
