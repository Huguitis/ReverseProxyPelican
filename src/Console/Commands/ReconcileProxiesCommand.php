<?php

namespace ReverseProxy\Console\Commands;

use Illuminate\Console\Command;
use ReverseProxy\Services\ProxyManager;

class ReconcileProxiesCommand extends Command
{
    protected $signature = 'p:reverse-proxy:reconcile';

    protected $description = 'Take down proxies whose allocation left the server and remove vhosts that no proxy owns.';

    public function handle(ProxyManager $manager): int
    {
        $orphaned = $manager->reconcile();
        $removed = $manager->sweepStaleVhosts();

        $this->components->info("Disabled {$orphaned} orphaned proxies, removed {$removed} stale vhosts.");

        return self::SUCCESS;
    }
}
