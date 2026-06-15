<?php

namespace ReverseProxy\Services;

use Illuminate\Support\Facades\File;
use ReverseProxy\Enums\SslMode;
use ReverseProxy\Exceptions\ProxyException;
use ReverseProxy\Models\ServerProxy;
use ReverseProxy\Support\NginxConfigBuilder;
use RuntimeException;

class NginxProxyService
{
    public function __construct(
        private readonly NginxConfigBuilder $builder,
        private readonly CommandRunner $runner,
        private readonly CertificateService $certificates,
    ) {}

    public function apply(ServerProxy $proxy, ?string $certificate = null, ?string $key = null): void
    {
        $domain = $this->builder->validateDomain($proxy->domain);
        $host = $this->builder->validateHost($proxy->targetHost());
        $port = $this->builder->validatePort($proxy->targetPort());

        $this->ensureWritableDir($this->sitesPath());

        $config = match ($proxy->ssl_mode) {
            SslMode::None => $this->builder->httpProxy($domain, $host, $port),
            SslMode::Manual => $this->buildManual($domain, $host, $port, $certificate, $key),
            SslMode::LetsEncrypt => $this->buildLetsEncrypt($proxy, $domain, $host, $port),
        };

        $this->writeAndReload($this->fileFor($domain), $config);
    }

    public function resync(ServerProxy $proxy): void
    {
        $this->apply($proxy);
    }

    public function remove(ServerProxy $proxy): void
    {
        $domain = $this->builder->validateDomain($proxy->domain);
        $file = $this->fileFor($domain);

        $existed = File::exists($file);
        File::delete($file);

        if ($existed) {
            $this->reload();
        }

        if ($proxy->ssl_mode === SslMode::Manual) {
            $this->certificates->removeManual($domain);
        }

        if ($proxy->ssl_mode === SslMode::LetsEncrypt) {
            $this->certificates->deleteLetsEncrypt($domain);
        }
    }

    private function buildManual(string $domain, string $host, int $port, ?string $certificate, ?string $key): string
    {
        if ($certificate !== null && $key !== null && trim($certificate) !== '' && trim($key) !== '') {
            [$certPath, $keyPath] = $this->certificates->storeManual($domain, $certificate, $key);
        } elseif ($this->certificates->hasManualCertificate($domain)) {
            [$certPath, $keyPath] = $this->certificates->paths($domain);
        } else {
            throw new ProxyException('A certificate and private key are required for manual SSL.');
        }

        return $this->builder->httpsProxy($domain, $host, $port, $certPath, $keyPath);
    }

    private function buildLetsEncrypt(ServerProxy $proxy, string $domain, string $host, int $port): string
    {
        if (! config('reverse-proxy.letsencrypt.enabled')) {
            throw new ProxyException("Let's Encrypt is not available. Choose another SSL mode.");
        }

        $this->writeAndReload($this->fileFor($domain), $this->builder->httpProxy($domain, $host, $port, withAcme: true));

        [$certPath, $keyPath] = $this->certificates->obtainLetsEncrypt($domain);

        return $this->builder->httpsProxy($domain, $host, $port, $certPath, $keyPath, withAcme: true);
    }

    private function writeAndReload(string $file, string $config): void
    {
        $previous = File::exists($file) ? File::get($file) : null;

        File::put($file, $config);

        try {
            $this->runner->run((string) config('reverse-proxy.nginx.test_command', 'nginx -t'));
        } catch (RuntimeException $exception) {
            if ($previous === null) {
                File::delete($file);
            } else {
                File::put($file, $previous);
            }

            throw new RuntimeException('Nginx rejected the generated configuration: ' . $exception->getMessage(), 0, $exception);
        }

        $this->reload();
    }

    private function reload(): void
    {
        $this->runner->run((string) config('reverse-proxy.nginx.reload_command', 'nginx -s reload'));
    }

    private function fileFor(string $domain): string
    {
        return $this->sitesPath() . '/' . $this->builder->fileName($domain);
    }

    private function sitesPath(): string
    {
        return rtrim((string) config('reverse-proxy.nginx.sites_path'), '/');
    }

    private function ensureWritableDir(string $dir): void
    {
        if (! File::isDirectory($dir) && ! @mkdir($dir, 0755, true) && ! File::isDirectory($dir)) {
            throw new RuntimeException(
                "Cannot create \"{$dir}\". Run the one-time setup as root: "
                . 'sudo bash plugins/reverse-proxy/scripts/setup.sh'
            );
        }

        if (! is_writable($dir)) {
            throw new RuntimeException(
                "\"{$dir}\" is not writable by the panel user. Run the one-time setup as root: "
                . 'sudo bash plugins/reverse-proxy/scripts/setup.sh'
            );
        }
    }
}
