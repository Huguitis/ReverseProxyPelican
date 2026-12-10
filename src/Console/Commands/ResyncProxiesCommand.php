<?php

namespace ReverseProxy\Console\Commands;

use Illuminate\Console\Command;
use ReverseProxy\Enums\ProxyStatus;
use ReverseProxy\Models\ServerProxy;
use ReverseProxy\Services\ProxyManager;

class ResyncProxiesCommand extends Command
{
    protected $signature = 'p:reverse-proxy:resync
        {--server=* : Only re-sync the proxies of these server ids}
        {--sync : Apply the configuration in this process instead of queueing it}';

    protected $description = 'Rebuild the Nginx configuration of every reverse proxy.';

    public function handle(ProxyManager $manager): int
    {
        $servers = array_filter(array_map('intval', (array) $this->option('server')));

        $proxies = ServerProxy::query()
            ->when($servers !== [], fn ($query) => $query->whereIn('server_id', $servers))
            ->orderBy('id')
            ->get();

        if ($proxies->isEmpty()) {
            $this->components->info('No reverse proxies to re-sync.');

            return self::SUCCESS;
        }

        $failed = 0;

        foreach ($proxies as $proxy) {
            if (! $this->option('sync')) {
                $manager->resync($proxy);
                $this->components->twoColumnDetail($proxy->domain, 'queued');

                continue;
            }

            $applied = $manager->apply($proxy);
            $proxy->refresh();

            $this->components->twoColumnDetail(
                $proxy->domain,
                $applied ? '<fg=green>' . $proxy->status->getLabel() . '</>' : '<fg=red>' . ($proxy->status_message ?? $proxy->status->getLabel()) . '</>',
            );

            if (! $applied && $proxy->status !== ProxyStatus::Orphaned) {
                $failed++;
            }
        }

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
