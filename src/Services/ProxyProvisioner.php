<?php

namespace ReverseProxy\Services;

use App\Models\Server;
use InvalidArgumentException;
use ReverseProxy\Models\ServerProxy;
use Throwable;

class ProxyProvisioner
{
    public function __construct(private readonly NginxProxyService $nginx) {}

    public function create(Server $server, array $data): ServerProxy
    {
        $domain = strtolower(trim((string) $data['domain']));

        $this->assertDomainAllowed($server, $domain);
        $this->assertAllocationBelongsToServer($server, (int) $data['allocation_id']);

        $proxy = new ServerProxy([
            'domain' => $domain,
            'ssl_mode' => $data['ssl_mode'],
            'allocation_id' => $data['allocation_id'],
        ]);
        $proxy->server_id = $server->id;
        $proxy->save();

        try {
            $this->nginx->apply($proxy, $data['ssl_certificate'] ?? null, $data['ssl_key'] ?? null);
        } catch (Throwable $exception) {
            $proxy->delete();

            throw $exception;
        }

        return $proxy->refresh();
    }

    private function assertDomainAllowed(Server $server, string $domain): void
    {
        $domain = strtolower(trim($domain));

        $forbidden = array_filter([
            $server->node?->fqdn,
            parse_url((string) config('app.url'), PHP_URL_HOST),
        ]);

        if (in_array($domain, array_map('strtolower', $forbidden), true)) {
            throw new InvalidArgumentException('The domain cannot point at the panel or the node itself.');
        }
    }

    private function assertAllocationBelongsToServer(Server $server, int $allocationId): void
    {
        if (! $server->allocations()->whereKey($allocationId)->exists()) {
            throw new InvalidArgumentException('The selected allocation does not belong to this server.');
        }
    }
}
