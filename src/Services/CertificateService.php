<?php

namespace ReverseProxy\Services;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use ReverseProxy\Enums\SslMode;
use ReverseProxy\Exceptions\CommandException;
use ReverseProxy\Exceptions\ProxyException;
use ReverseProxy\Models\ServerProxy;
use ReverseProxy\Support\NginxConfigBuilder;
use RuntimeException;

class CertificateService
{
    public function __construct(
        private readonly CommandRunner $runner,
        private readonly NginxConfigBuilder $builder,
    ) {}

    /** @return array{string, string} */
    public function paths(string $domain): array
    {
        $dir = rtrim((string) config('reverse-proxy.nginx.certs_path'), '/') . '/' . Str::beforeLast($this->builder->fileName($domain), '.conf');

        return ["{$dir}/fullchain.pem", "{$dir}/privkey.pem"];
    }

    public function hasManualCertificate(string $domain): bool
    {
        [$cert, $key] = $this->paths($domain);

        return File::exists($cert) && File::exists($key);
    }

    /** @return array{string, string} */
    public function manualPaths(string $domain): array
    {
        if (! $this->hasManualCertificate($domain)) {
            throw new ProxyException(trans('reverse-proxy::strings.errors.certificate_required'));
        }

        return $this->paths($domain);
    }

    public function inspectManual(string $domain, string $certificate, string $key): CarbonImmutable
    {
        $x509 = @openssl_x509_read($certificate);
        if ($x509 === false) {
            throw new ProxyException(trans('reverse-proxy::strings.errors.certificate_invalid'));
        }

        $privateKey = @openssl_pkey_get_private($key);
        if ($privateKey === false) {
            throw new ProxyException(trans('reverse-proxy::strings.errors.key_invalid'));
        }

        if (! openssl_x509_check_private_key($x509, $privateKey)) {
            throw new ProxyException(trans('reverse-proxy::strings.errors.key_mismatch'));
        }

        $info = openssl_x509_parse($x509);
        if ($info === false) {
            throw new ProxyException(trans('reverse-proxy::strings.errors.certificate_invalid'));
        }

        $validFrom = CarbonImmutable::createFromTimestamp($info['validFrom_time_t']);
        $validTo = CarbonImmutable::createFromTimestamp($info['validTo_time_t']);

        if ($validTo->isPast()) {
            throw new ProxyException(trans('reverse-proxy::strings.errors.certificate_expired', ['date' => $validTo->toDateString()]));
        }

        if ($validFrom->isFuture()) {
            throw new ProxyException(trans('reverse-proxy::strings.errors.certificate_not_yet_valid', ['date' => $validFrom->toDateString()]));
        }

        if (! $this->coversDomain($info, $domain)) {
            throw new ProxyException(trans('reverse-proxy::strings.errors.certificate_domain_mismatch', [
                'domain' => $domain,
                'names' => implode(', ', $this->certificateNames($info)) ?: '-',
            ]));
        }

        return $validTo;
    }

    public function storeManual(string $domain, string $certificate, string $key): CarbonImmutable
    {
        $expiresAt = $this->inspectManual($domain, $certificate, $key);

        [$certPath, $keyPath] = $this->paths($domain);

        File::ensureDirectoryExists(dirname($certPath), 0750);

        $this->writeFile($keyPath, $this->normalisePem($key), 0600);
        $this->writeFile($certPath, $this->normalisePem($certificate), 0644);

        return $expiresAt;
    }

    public function removeManual(string $domain): void
    {
        [$certPath] = $this->paths($domain);

        File::deleteDirectory(dirname($certPath));
    }

    /** @return array{string, string} */
    public function obtainLetsEncrypt(string $domain): array
    {
        $email = trim((string) config('reverse-proxy.letsencrypt.email'));
        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new ProxyException(trans('reverse-proxy::strings.errors.letsencrypt_not_configured'));
        }

        $webroot = rtrim((string) config('reverse-proxy.letsencrypt.webroot'), '/');
        File::ensureDirectoryExists($webroot, 0755);

        $args = [
            (string) config('reverse-proxy.letsencrypt.certbot', 'certbot'),
            'certonly',
            '--webroot',
            '-w', escapeshellarg($webroot),
            '-d', escapeshellarg($domain),
            '--cert-name', escapeshellarg($domain),
            '--non-interactive',
            '--agree-tos',
            '--keep-until-expiring',
            '--no-eff-email',
            '-m', escapeshellarg($email),
        ];

        if (config('reverse-proxy.letsencrypt.staging')) {
            $args[] = '--staging';
        }

        try {
            $this->runner->run(implode(' ', $args));
        } catch (CommandException $exception) {
            report($exception);

            throw $this->describeCertbotFailure($domain, $exception->detail());
        }

        [$certPath, $keyPath] = $this->letsEncryptPaths($domain);
        $live = dirname($certPath);

        if (is_readable($live) && (! File::exists($certPath) || ! File::exists($keyPath))) {
            throw new RuntimeException("certbot reported success but {$certPath} was not found.");
        }

        return [$certPath, $keyPath];
    }

    public function deleteLetsEncrypt(string $domain): void
    {
        if (! config('reverse-proxy.letsencrypt.delete_on_remove')) {
            return;
        }

        $this->runner->run(implode(' ', [
            (string) config('reverse-proxy.letsencrypt.certbot', 'certbot'),
            'delete',
            '--non-interactive',
            '--cert-name', escapeshellarg($domain),
        ]));
    }

    public function expiryFor(ServerProxy $proxy): ?CarbonImmutable
    {
        $path = match ($proxy->ssl_mode) {
            SslMode::None => null,
            SslMode::Manual => $this->paths($proxy->domain)[0],
            SslMode::LetsEncrypt => $this->letsEncryptPaths($proxy->domain)[0],
        };

        if ($path === null) {
            return null;
        }

        if (is_readable($path)) {
            $info = @openssl_x509_parse((string) file_get_contents($path));

            if ($info !== false) {
                return CarbonImmutable::createFromTimestamp($info['validTo_time_t']);
            }
        }

        return $this->probeExpiry($proxy->domain);
    }

    public function probeExpiry(string $domain): ?CarbonImmutable
    {
        $host = (string) config('reverse-proxy.certificates.probe_host', '127.0.0.1');
        $address = filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) ? "[{$host}]" : $host;

        $context = stream_context_create(['ssl' => [
            'peer_name' => $domain,
            'SNI_enabled' => true,
            'verify_peer' => false,
            'verify_peer_name' => false,
            'allow_self_signed' => true,
            'capture_peer_cert' => true,
        ]]);

        $client = @stream_socket_client("ssl://{$address}:443", $errno, $error, 5, STREAM_CLIENT_CONNECT, $context);
        if ($client === false) {
            return null;
        }

        $params = stream_context_get_params($client);
        fclose($client);

        $certificate = $params['options']['ssl']['peer_certificate'] ?? null;
        $info = $certificate ? openssl_x509_parse($certificate) : false;

        if ($info === false || ! $this->coversDomain($info, $domain)) {
            return null;
        }

        return CarbonImmutable::createFromTimestamp($info['validTo_time_t']);
    }

    /** @return array{string, string} */
    private function letsEncryptPaths(string $domain): array
    {
        $live = rtrim((string) config('reverse-proxy.letsencrypt.live_path'), '/') . '/' . $domain;

        return ["{$live}/fullchain.pem", "{$live}/privkey.pem"];
    }

    /** @param  array<string, mixed>  $info */
    private function coversDomain(array $info, string $domain): bool
    {
        foreach ($this->certificateNames($info) as $name) {
            if ($name === $domain) {
                return true;
            }

            if (str_starts_with($name, '*.') && substr_count($domain, '.') === substr_count($name, '.') && str_ends_with($domain, substr($name, 1))) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $info
     * @return string[]
     */
    private function certificateNames(array $info): array
    {
        $names = [];

        foreach (explode(',', (string) ($info['extensions']['subjectAltName'] ?? '')) as $entry) {
            $entry = trim($entry);

            if (str_starts_with($entry, 'DNS:')) {
                $names[] = strtolower(substr($entry, 4));
            }
        }

        if ($names === [] && isset($info['subject']['CN'])) {
            $names = array_map('strtolower', (array) $info['subject']['CN']);
        }

        return array_values(array_unique($names));
    }

    private function writeFile(string $path, string $contents, int $mode): void
    {
        $temporary = $path . '.' . Str::random(8) . '.tmp';

        File::put($temporary, '');
        chmod($temporary, $mode);
        File::put($temporary, $contents);
        File::move($temporary, $path);
    }

    private function normalisePem(string $value): string
    {
        return rtrim(str_replace("\r\n", "\n", trim($value))) . "\n";
    }

    private function describeCertbotFailure(string $domain, string $detail): ProxyException
    {
        $detail = strtolower($detail);

        $reason = match (true) {
            str_contains($detail, 'public suffix') || str_contains($detail, 'invalid identifiers') => 'invalid_domain',
            str_contains($detail, 'nxdomain') || str_contains($detail, 'dns problem') || str_contains($detail, 'no record')
                || str_contains($detail, 'could not be resolved') || str_contains($detail, 'no valid a records') => 'dns',
            str_contains($detail, 'rate limit') || str_contains($detail, 'too many') => 'rate_limit',
            str_contains($detail, 'connection') || str_contains($detail, 'timeout') || str_contains($detail, 'unauthorized')
                || str_contains($detail, 'fetching') || str_contains($detail, '404') => 'unreachable',
            default => 'generic',
        };

        return new ProxyException(trans("reverse-proxy::strings.errors.certbot.{$reason}", ['domain' => $domain]));
    }
}
