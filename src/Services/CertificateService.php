<?php

namespace ReverseProxy\Services;

use Illuminate\Support\Facades\File;
use InvalidArgumentException;
use ReverseProxy\Exceptions\CommandException;
use ReverseProxy\Exceptions\ProxyException;
use ReverseProxy\Support\NginxConfigBuilder;
use RuntimeException;

class CertificateService
{
    public function __construct(
        private readonly CommandRunner $runner,
        private readonly NginxConfigBuilder $builder,
    ) {}

    public function paths(string $domain): array
    {
        $dir = rtrim((string) config('reverse-proxy.nginx.certs_path'), '/') . '/' . $this->builder->fileName($domain);
        $dir = preg_replace('/\.conf$/', '', $dir);

        return ["{$dir}/fullchain.pem", "{$dir}/privkey.pem"];
    }

    public function hasManualCertificate(string $domain): bool
    {
        [$cert, $key] = $this->paths($domain);

        return File::exists($cert) && File::exists($key);
    }

    public function storeManual(string $domain, string $certificate, string $key): array
    {
        $this->assertPem($certificate, 'CERTIFICATE', 'certificate');
        $this->assertPrivateKey($key);

        [$certPath, $keyPath] = $this->paths($domain);
        $dir = dirname($certPath);

        File::ensureDirectoryExists($dir, 0750);

        File::put($certPath, $this->normalisePem($certificate));
        File::put($keyPath, $this->normalisePem($key));

        @chmod($keyPath, 0640);
        @chmod($certPath, 0644);

        return [$certPath, $keyPath];
    }

    public function removeManual(string $domain): void
    {
        [$certPath] = $this->paths($domain);

        File::deleteDirectory(dirname($certPath));
    }

    public function obtainLetsEncrypt(string $domain): array
    {
        $email = trim((string) config('reverse-proxy.letsencrypt.email'));
        if ($email === '') {
            throw new ProxyException("Let's Encrypt is not fully set up on this panel. Choose another SSL mode or contact an administrator.");
        }

        $webroot = rtrim((string) config('reverse-proxy.letsencrypt.webroot'), '/');
        File::ensureDirectoryExists($webroot, 0755);

        $certbot = (string) config('reverse-proxy.letsencrypt.certbot', 'certbot');

        $args = [
            $certbot,
            'certonly',
            '--webroot',
            '-w', escapeshellarg($webroot),
            '-d', escapeshellarg($domain),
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
            throw $this->describeCertbotFailure($domain, $exception->detail());
        }

        $live = rtrim((string) config('reverse-proxy.letsencrypt.live_path'), '/') . '/' . $domain;
        $certPath = "{$live}/fullchain.pem";
        $keyPath = "{$live}/privkey.pem";

        if (is_readable($live) && (! File::exists($certPath) || ! File::exists($keyPath))) {
            throw new RuntimeException("certbot reported success but {$certPath} was not found.");
        }

        return [$certPath, $keyPath];
    }

    private function describeCertbotFailure(string $domain, string $detail): ProxyException
    {
        $detail = strtolower($detail);

        $message = match (true) {
            str_contains($detail, 'public suffix') || str_contains($detail, 'invalid identifiers')
                => "\"{$domain}\" is not a valid public domain. Use a real, registered domain name.",
            str_contains($detail, 'nxdomain') || str_contains($detail, 'dns problem') || str_contains($detail, 'no record') || str_contains($detail, 'could not be resolved') || str_contains($detail, 'no valid a records')
                => "DNS for \"{$domain}\" does not point to this server yet. Add an A/AAAA record and try again.",
            str_contains($detail, 'rate limit') || str_contains($detail, 'too many')
                => "Let's Encrypt's rate limit for \"{$domain}\" was reached. Please try again later.",
            str_contains($detail, 'connection') || str_contains($detail, 'timeout') || str_contains($detail, 'unauthorized') || str_contains($detail, 'fetching') || str_contains($detail, '404')
                => "Let's Encrypt could not reach \"{$domain}\" on port 80. Make sure it resolves to this server and port 80 is open.",
            default
                => "A certificate could not be issued for \"{$domain}\". Make sure the domain resolves to this server and port 80 is reachable.",
        };

        return new ProxyException($message);
    }

    public function deleteLetsEncrypt(string $domain): void
    {
        if (! config('reverse-proxy.letsencrypt.delete_on_remove')) {
            return;
        }

        $certbot = (string) config('reverse-proxy.letsencrypt.certbot', 'certbot');

        $this->runner->run(implode(' ', [
            $certbot, 'delete', '--non-interactive', '--cert-name', escapeshellarg($domain),
        ]));
    }

    private function assertPem(string $value, string $marker, string $label): void
    {
        if (! str_contains($value, "-----BEGIN {$marker}-----") || ! str_contains($value, "-----END {$marker}-----")) {
            throw new InvalidArgumentException("The supplied {$label} is not a valid PEM block.");
        }
    }

    private function assertPrivateKey(string $value): void
    {
        $valid = str_contains($value, '-----BEGIN PRIVATE KEY-----')
            || str_contains($value, '-----BEGIN RSA PRIVATE KEY-----')
            || str_contains($value, '-----BEGIN EC PRIVATE KEY-----');

        if (! $valid) {
            throw new InvalidArgumentException('The supplied private key is not a valid PEM block.');
        }
    }

    private function normalisePem(string $value): string
    {
        return rtrim(str_replace("\r\n", "\n", trim($value))) . "\n";
    }
}
