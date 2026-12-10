<?php

namespace ReverseProxy\Console\Commands;

use Illuminate\Console\Command;
use ReverseProxy\Enums\ProxyStatus;
use ReverseProxy\Enums\SslMode;
use ReverseProxy\Models\ServerProxy;
use ReverseProxy\Services\ProxyManager;
use Throwable;

class CheckProxyCertificatesCommand extends Command
{
    protected $signature = 'p:reverse-proxy:certificates';

    protected $description = 'Refresh the stored expiry date of every reverse proxy certificate.';

    public function handle(ProxyManager $manager): int
    {
        $warningDays = (int) config('reverse-proxy.certificates.expiry_warning_days', 14);

        ServerProxy::query()
            ->where('status', ProxyStatus::Active->value)
            ->where('ssl_mode', '!=', SslMode::None->value)
            ->lazyById()
            ->each(function (ServerProxy $proxy) use ($manager, $warningDays) {
                try {
                    $expiresAt = $manager->refreshCertificateExpiry($proxy);
                } catch (Throwable $exception) {
                    report($exception);
                    $expiresAt = null;
                }

                if ($expiresAt === null) {
                    $this->components->twoColumnDetail($proxy->domain, '<fg=yellow>unknown</>');

                    return;
                }

                $color = $expiresAt->isBefore(now()->addDays($warningDays)) ? 'red' : 'green';
                $this->components->twoColumnDetail($proxy->domain, "<fg={$color}>{$expiresAt->toDateString()}</>");
            });

        return self::SUCCESS;
    }
}
