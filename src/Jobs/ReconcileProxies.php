<?php

namespace ReverseProxy\Jobs;

use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use ReverseProxy\Services\ProxyManager;

class ReconcileProxies implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(public ?int $serverId = null) {}

    public function uniqueId(): string
    {
        return (string) ($this->serverId ?? 'all');
    }

    public function handle(ProxyManager $manager): void
    {
        $manager->reconcile($this->serverId);
    }
}
