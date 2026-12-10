<?php

namespace ReverseProxy\Services;

use App\Facades\Activity;
use App\Models\Allocation;
use App\Models\Server;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use ReverseProxy\Enums\ProxyStatus;
use ReverseProxy\Enums\SslMode;
use ReverseProxy\Exceptions\OrphanedProxyException;
use ReverseProxy\Exceptions\ProxyException;
use ReverseProxy\Jobs\ApplyProxyConfiguration;
use ReverseProxy\Models\ServerProxy;
use ReverseProxy\Support\NginxConfigBuilder;
use ReverseProxy\Support\ProxyError;
use Throwable;

class ProxyManager
{
    public function __construct(
        private readonly NginxProxyService $nginx,
        private readonly CertificateService $certificates,
        private readonly DomainValidator $domains,
        private readonly NginxConfigBuilder $builder,
    ) {}

    /** @return Collection<int, Allocation> */
    public function eligibleAllocations(Server $server): Collection
    {
        return $server->allocations
            ->filter(fn (Allocation $allocation) => $this->builder->isEligibleHost((string) ($allocation->alias ?: $allocation->ip)))
            ->values();
    }

    /** @param  array<string, mixed>  $data */
    public function create(Server $server, array $data, bool $enforceLimit = true): ServerProxy
    {
        $domain = $this->domains->validate((string) ($data['domain'] ?? ''));
        $sslMode = $this->selectableSslMode($data['ssl_mode'] ?? null);
        $allocation = $this->allocationFor($server, (int) ($data['allocation_id'] ?? 0));
        [$certificate, $key] = $this->certificateInput($data);

        if ($sslMode === SslMode::Manual) {
            if ($certificate === null || $key === null) {
                throw new ProxyException(trans('reverse-proxy::strings.errors.certificate_required'));
            }

            $this->certificates->inspectManual($domain, $certificate, $key);
        }

        try {
            $proxy = DB::transaction(function () use ($server, $domain, $sslMode, $allocation, $enforceLimit) {
                $limit = (int) Server::query()->whereKey($server->id)->lockForUpdate()->value('proxy_limit');

                if ($enforceLimit && ServerProxy::query()->where('server_id', $server->id)->count() >= $limit) {
                    throw new ProxyException(trans('reverse-proxy::strings.limit_reached'));
                }

                $proxy = new ServerProxy([
                    'domain' => $domain,
                    'ssl_mode' => $sslMode,
                    'allocation_id' => $allocation->id,
                ]);
                $proxy->server_id = $server->id;
                $proxy->status = ProxyStatus::Pending;
                $proxy->save();

                return $proxy;
            });
        } catch (UniqueConstraintViolationException) {
            throw new ProxyException(trans('reverse-proxy::strings.errors.domain_taken', ['domain' => $domain]));
        }

        if ($sslMode === SslMode::Manual) {
            try {
                $proxy->certificate_expires_at = $this->certificates->storeManual($domain, $certificate, $key);
                $proxy->save();
            } catch (Throwable $exception) {
                $proxy->delete();

                throw $exception;
            }
        }

        $this->log('create', $proxy);
        $this->dispatchApply($proxy);

        return $proxy;
    }

    /** @param  array<string, mixed>  $data */
    public function update(ServerProxy $proxy, array $data): ServerProxy
    {
        $previousMode = $proxy->ssl_mode;
        $sslMode = $this->selectableSslMode($data['ssl_mode'] ?? $previousMode, $previousMode);
        $allocation = $this->allocationFor($proxy->server, (int) ($data['allocation_id'] ?? $proxy->allocation_id));
        [$certificate, $key] = $this->certificateInput($data);

        $expiresAt = $proxy->certificate_expires_at;

        if ($sslMode === SslMode::Manual) {
            if ($certificate !== null && $key !== null) {
                $expiresAt = $this->withLock($proxy->domain, fn () => $this->certificates->storeManual($proxy->domain, $certificate, $key));
            } elseif (! $this->certificates->hasManualCertificate($proxy->domain)) {
                throw new ProxyException(trans('reverse-proxy::strings.errors.certificate_required'));
            }
        }

        $proxy->fill([
            'ssl_mode' => $sslMode,
            'allocation_id' => $allocation->id,
        ]);
        $proxy->status = ProxyStatus::Pending;
        $proxy->status_message = null;
        $proxy->certificate_expires_at = $sslMode->usesSsl() ? $expiresAt : null;
        $proxy->save();

        $this->log('update', $proxy);
        $this->dispatchApply($proxy, $previousMode !== $sslMode ? $previousMode : null);

        return $proxy;
    }

    public function resync(ServerProxy $proxy): void
    {
        $proxy->status = ProxyStatus::Pending;
        $proxy->status_message = null;
        $proxy->save();

        $this->log('resync', $proxy);
        $this->dispatchApply($proxy);
    }

    public function delete(ServerProxy $proxy, bool $force = false): void
    {
        $this->withLock($proxy->domain, function () use ($proxy, $force) {
            try {
                $this->nginx->remove($proxy);
            } catch (Throwable $exception) {
                if (! $force) {
                    throw $exception;
                }

                report($exception);
            }

            $proxy->delete();
        }, wait: $force ? $this->lockSeconds() : 10);

        if (! $force) {
            $this->log('delete', $proxy);
        }
    }

    public function apply(ServerProxy $proxy, ?SslMode $previousMode = null): bool
    {
        return $this->withLock($proxy->domain, function () use ($proxy, $previousMode) {
            $proxy = $proxy->fresh();

            if ($proxy === null) {
                return false;
            }

            try {
                $this->nginx->apply($proxy);
            } catch (OrphanedProxyException) {
                $this->orphan($proxy);

                return false;
            } catch (Throwable $exception) {
                $proxy->status = ProxyStatus::Failed;
                $proxy->status_message = ProxyError::userMessage($exception);
                $proxy->save();

                return false;
            }

            if ($previousMode !== null && $previousMode !== $proxy->ssl_mode) {
                $this->removeCertificates($proxy->domain, $previousMode);
            }

            $proxy->status = ProxyStatus::Active;
            $proxy->status_message = null;
            $proxy->certificate_expires_at = $proxy->ssl_mode->usesSsl()
                ? ($this->servedExpiry($proxy) ?? $proxy->certificate_expires_at)
                : null;
            $proxy->save();

            return true;
        }, wait: $this->lockSeconds());
    }

    public function reconcile(?int $serverId = null): int
    {
        $orphaned = 0;

        ServerProxy::query()
            ->when($serverId !== null, fn ($query) => $query->where('server_id', $serverId))
            ->where('status', '!=', ProxyStatus::Orphaned->value)
            ->where(fn ($query) => $query
                ->whereNull('allocation_id')
                ->orWhereDoesntHave('allocation', fn ($allocation) => $allocation->whereColumn('allocations.server_id', 'server_proxies.server_id')))
            ->lazyById()
            ->each(function (ServerProxy $proxy) use (&$orphaned) {
                $this->withLock($proxy->domain, function () use ($proxy, &$orphaned) {
                    $proxy = $proxy->fresh();

                    if ($proxy === null || $proxy->status === ProxyStatus::Orphaned || $proxy->hasOwnedAllocation()) {
                        return;
                    }

                    $this->orphan($proxy);
                    $orphaned++;
                }, wait: $this->lockSeconds());
            });

        return $orphaned;
    }

    public function sweepStaleVhosts(): int
    {
        $removed = 0;

        foreach ($this->nginx->managedDomains() as $domain) {
            try {
                $this->withLock($domain, function () use ($domain, &$removed) {
                    $inUse = ServerProxy::query()
                        ->where('domain', $domain)
                        ->where('status', '!=', ProxyStatus::Orphaned->value)
                        ->exists();

                    if (! $inUse) {
                        $this->nginx->removeVhost($domain);
                        $removed++;
                    }
                }, wait: 10);
            } catch (Throwable $exception) {
                report($exception);
            }
        }

        return $removed;
    }

    public function refreshCertificateExpiry(ServerProxy $proxy): ?CarbonImmutable
    {
        if (! $proxy->ssl_mode->usesSsl() || $proxy->status !== ProxyStatus::Active) {
            return null;
        }

        $expiresAt = $this->certificates->expiryFor($proxy);

        if ($expiresAt !== null) {
            $proxy->certificate_expires_at = $expiresAt;
            $proxy->save();
        }

        return $expiresAt;
    }

    private function orphan(ServerProxy $proxy): void
    {
        try {
            $this->nginx->removeVhost($proxy->domain);
        } catch (Throwable $exception) {
            report($exception);
        }

        $proxy->status = ProxyStatus::Orphaned;
        $proxy->status_message = trans('reverse-proxy::strings.errors.allocation_lost');
        $proxy->save();

        $this->log('orphan', $proxy);
    }

    private function removeCertificates(string $domain, SslMode $mode): void
    {
        try {
            match ($mode) {
                SslMode::Manual => $this->certificates->removeManual($domain),
                SslMode::LetsEncrypt => $this->certificates->deleteLetsEncrypt($domain),
                SslMode::None => null,
            };
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    private function servedExpiry(ServerProxy $proxy): ?CarbonImmutable
    {
        for ($attempt = 0; $attempt < 3; $attempt++) {
            if ($expiresAt = $this->certificates->expiryFor($proxy)) {
                return $expiresAt;
            }

            sleep(1);
        }

        return null;
    }

    private function selectableSslMode(mixed $state, ?SslMode $current = null): SslMode
    {
        $mode = SslMode::fromState($state);

        if ($mode === null) {
            throw new ProxyException(trans('reverse-proxy::strings.errors.ssl_mode_invalid'));
        }

        if ($mode === SslMode::LetsEncrypt && $current !== SslMode::LetsEncrypt && ! config('reverse-proxy.letsencrypt.enabled')) {
            throw new ProxyException(trans('reverse-proxy::strings.errors.letsencrypt_unavailable'));
        }

        return $mode;
    }

    private function allocationFor(Server $server, int $allocationId): Allocation
    {
        $allocation = $server->allocations()->whereKey($allocationId)->first();

        if ($allocation === null) {
            throw new ProxyException(trans('reverse-proxy::strings.errors.allocation_not_owned'));
        }

        $host = (string) ($allocation->alias ?: $allocation->ip);

        if (! $this->builder->isEligibleHost($host)) {
            throw new ProxyException(trans('reverse-proxy::strings.errors.host_wildcard', ['host' => $host]));
        }

        return $allocation;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{?string, ?string}
     */
    private function certificateInput(array $data): array
    {
        $certificate = trim((string) ($data['ssl_certificate'] ?? ''));
        $key = trim((string) ($data['ssl_key'] ?? ''));

        return [$certificate !== '' ? $certificate : null, $key !== '' ? $key : null];
    }

    private function dispatchApply(ServerProxy $proxy, ?SslMode $previousMode = null): void
    {
        ApplyProxyConfiguration::dispatch($proxy, $previousMode, user()?->id)->afterCommit();
    }

    private function log(string $event, ServerProxy $proxy): void
    {
        Activity::event("server:proxy.{$event}")
            ->subject($proxy->server)
            ->property('domain', $proxy->domain)
            ->log();
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    private function withLock(string $domain, Closure $callback, int $wait = 10): mixed
    {
        return Cache::lock('reverse-proxy:proxy:' . $domain, $this->lockSeconds())->block($wait, $callback);
    }

    private function lockSeconds(): int
    {
        return max(300, (int) config('reverse-proxy.nginx.command_timeout', 120) * 6);
    }
}
