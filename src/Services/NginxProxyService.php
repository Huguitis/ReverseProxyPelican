<?php

namespace ReverseProxy\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use ReverseProxy\Enums\SslMode;
use ReverseProxy\Exceptions\CommandException;
use ReverseProxy\Exceptions\OrphanedProxyException;
use ReverseProxy\Exceptions\ProxyException;
use ReverseProxy\Models\ServerProxy;
use ReverseProxy\Support\NginxConfigBuilder;
use RuntimeException;
use Throwable;

class NginxProxyService
{
    private const LOCK = 'reverse-proxy:nginx';

    public function __construct(
        private readonly NginxConfigBuilder $builder,
        private readonly CommandRunner $runner,
        private readonly CertificateService $certificates,
    ) {}

    public function apply(ServerProxy $proxy): void
    {
        $domain = $this->builder->validateDomain($proxy->domain);

        if (! $proxy->hasOwnedAllocation()) {
            throw new OrphanedProxyException(trans('reverse-proxy::strings.errors.allocation_lost'));
        }

        $host = $this->builder->validateHost((string) $proxy->targetHost());
        $port = $this->builder->validatePort((int) $proxy->targetPort());

        $this->prepareSitesDirectory();

        $file = $this->fileFor($domain);
        $previous = $this->read($file);

        try {
            $config = match ($proxy->ssl_mode) {
                SslMode::None => $this->builder->httpProxy($domain, $host, $port),
                SslMode::Manual => $this->builder->httpsProxy($domain, $host, $port, ...$this->certificates->manualPaths($domain)),
                SslMode::LetsEncrypt => $this->buildLetsEncrypt($domain, $host, $port, $file, $previous),
            };

            $this->install($file, $config, $domain);
        } catch (Throwable $exception) {
            $this->restore($file, $previous);

            throw $exception;
        }
    }

    public function remove(ServerProxy $proxy): void
    {
        $domain = $this->builder->validateDomain($proxy->domain);

        $this->removeVhost($domain);

        try {
            match ($proxy->ssl_mode) {
                SslMode::Manual => $this->certificates->removeManual($domain),
                SslMode::LetsEncrypt => $this->certificates->deleteLetsEncrypt($domain),
                SslMode::None => null,
            };
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    public function removeVhost(string $domain): void
    {
        $file = $this->fileFor($this->builder->validateDomain($domain));

        Cache::lock(self::LOCK, $this->lockSeconds())->block(60, function () use ($file) {
            if (! File::exists($file)) {
                return;
            }

            File::delete($file);
            $this->reload();
        });
    }

    public function removeSupportFiles(): void
    {
        $maps = $this->sitesPath() . '/' . NginxConfigBuilder::MAPS_FILE;

        if ($this->managedDomains() !== [] || ! File::exists($maps)) {
            return;
        }

        Cache::lock(self::LOCK, $this->lockSeconds())->block(60, function () use ($maps) {
            File::delete($maps);
            $this->reload();
        });
    }

    /** @return string[] */
    public function managedDomains(): array
    {
        $path = $this->sitesPath();

        if (! File::isDirectory($path)) {
            return [];
        }

        $domains = [];

        foreach (File::files($path) as $file) {
            $domain = $this->builder->domainFromFileName($file->getFilename());

            if ($domain !== null && $this->builder->isManaged((string) $this->read($file->getPathname()))) {
                $domains[] = $domain;
            }
        }

        return $domains;
    }

    private function buildLetsEncrypt(string $domain, string $host, int $port, string $file, ?string $previous): string
    {
        if ($previous === null || ! $this->builder->servesAcmeChallenge($previous)) {
            $this->install($file, $this->builder->httpProxy($domain, $host, $port, withAcme: true), $domain);
        }

        [$certPath, $keyPath] = $this->certificates->obtainLetsEncrypt($domain);

        return $this->builder->httpsProxy($domain, $host, $port, $certPath, $keyPath, withAcme: true);
    }

    private function install(string $file, string $config, string $domain): void
    {
        Cache::lock(self::LOCK, $this->lockSeconds())->block(60, function () use ($file, $config, $domain) {
            File::put($file, $config);

            try {
                $result = $this->runner->run((string) config('reverse-proxy.nginx.test_command', 'nginx -t'));
            } catch (CommandException $exception) {
                throw new RuntimeException('Nginx rejected the generated configuration: ' . $exception->getMessage(), 0, $exception);
            }

            if ($this->builder->hasServerNameConflict($result->output() . $result->errorOutput(), $domain)) {
                throw new ProxyException(trans('reverse-proxy::strings.errors.domain_conflict', ['domain' => $domain]));
            }

            $this->reload();
        });
    }

    private function restore(string $file, ?string $previous): void
    {
        try {
            Cache::lock(self::LOCK, $this->lockSeconds())->block(60, function () use ($file, $previous) {
                if ($this->read($file) === $previous) {
                    return;
                }

                $previous === null ? File::delete($file) : File::put($file, $previous);

                $this->reload();
            });
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    private function prepareSitesDirectory(): void
    {
        $dir = $this->sitesPath();

        if (! File::isDirectory($dir) && ! @mkdir($dir, 0755, true) && ! File::isDirectory($dir)) {
            throw new RuntimeException("Cannot create \"{$dir}\". Run the one-time setup as root: sudo bash plugins/reverse-proxy/scripts/setup.sh");
        }

        if (! is_writable($dir)) {
            throw new RuntimeException("\"{$dir}\" is not writable by the panel user. Run the one-time setup as root: sudo bash plugins/reverse-proxy/scripts/setup.sh");
        }

        $maps = $dir . '/' . NginxConfigBuilder::MAPS_FILE;
        $contents = $this->builder->maps();

        if ($this->read($maps) !== $contents) {
            File::put($maps, $contents);
        }
    }

    private function reload(): void
    {
        $this->runner->run((string) config('reverse-proxy.nginx.reload_command', 'nginx -s reload'));
    }

    private function read(string $file): ?string
    {
        return File::exists($file) ? File::get($file) : null;
    }

    private function fileFor(string $domain): string
    {
        return $this->sitesPath() . '/' . $this->builder->fileName($domain);
    }

    private function sitesPath(): string
    {
        return rtrim((string) config('reverse-proxy.nginx.sites_path'), '/');
    }

    private function lockSeconds(): int
    {
        return max(60, (int) config('reverse-proxy.nginx.command_timeout', 120) * 3);
    }
}
