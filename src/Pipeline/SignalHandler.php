<?php

declare(strict_types=1);

namespace Vendor\StreamEtl\Pipeline;

final class SignalHandler
{
    private bool $stopRequested = false;

    private ?int $receivedSignal = null;

    private bool $registered = false;

    public function register(): void
    {
        if ($this->registered) {
            return;
        }

        if (!function_exists('pcntl_async_signals') || !function_exists('pcntl_signal')) {
            return;
        }

        pcntl_async_signals(true);

        $callback = function (int $signal): void {
            $this->stopRequested = true;
            $this->receivedSignal = $signal;
        };

        pcntl_signal(SIGINT, $callback);
        pcntl_signal(SIGTERM, $callback);
        $this->registered = true;
    }

    public function requestStop(?int $signal = null): void
    {
        $this->stopRequested = true;
        $this->receivedSignal = $signal;
    }

    public function shouldStop(): bool
    {
        return $this->stopRequested;
    }

    public function getReceivedSignal(): ?int
    {
        return $this->receivedSignal;
    }

    public function reset(): void
    {
        $this->stopRequested = false;
        $this->receivedSignal = null;
    }
}
