<?php

namespace ReverseProxy\Support;

use ReverseProxy\Exceptions\ProxyException;

class NginxConfigBuilder
{
    public const MARKER = '# Managed by the Pelican Reverse Proxy plugin. Do not edit by hand.';

    public const MAPS_FILE = '00-pelican-reverse-proxy-maps.conf';

    private const CONNECTION_VARIABLE = '$pelican_proxy_connection';

    private const DOMAIN_PATTERN = '/^(?=.{1,253}$)(?!-)[a-z0-9-]{1,63}(?<!-)(\.(?!-)[a-z0-9-]{1,63}(?<!-))+$/';

    private const ACME_LOCATION = 'location ^~ /.well-known/acme-challenge/';

    public function normaliseDomain(string $domain): string
    {
        return rtrim(strtolower(trim($domain)), '.');
    }

    public function isValidDomain(string $domain): bool
    {
        if (! preg_match(self::DOMAIN_PATTERN, $domain) || filter_var($domain, FILTER_VALIDATE_IP)) {
            return false;
        }

        return (bool) preg_match('/[a-z]/', substr($domain, strrpos($domain, '.') + 1));
    }

    public function validateDomain(string $domain): string
    {
        $domain = $this->normaliseDomain($domain);

        if (! $this->isValidDomain($domain)) {
            throw new ProxyException(trans('reverse-proxy::strings.errors.domain_invalid', ['domain' => $domain]));
        }

        return $domain;
    }

    public function validateHost(string $host): string
    {
        $host = trim($host);

        if (in_array($host, ['0.0.0.0', '::'], true)) {
            throw new ProxyException(trans('reverse-proxy::strings.errors.host_wildcard', ['host' => $host]));
        }

        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return $host;
        }

        if (preg_match('/^(?=.{1,253}$)(?!-)[a-z0-9-]{1,63}(?<!-)(\.(?!-)[a-z0-9-]{1,63}(?<!-))*$/i', $host)) {
            return $host;
        }

        throw new ProxyException(trans('reverse-proxy::strings.errors.host_invalid', ['host' => $host]));
    }

    public function validatePort(int $port): int
    {
        if ($port < 1 || $port > 65535) {
            throw new ProxyException(trans('reverse-proxy::strings.errors.port_invalid', ['port' => $port]));
        }

        return $port;
    }

    public function isEligibleHost(string $host): bool
    {
        return $host !== '' && ! in_array($host, ['0.0.0.0', '::'], true);
    }

    public function fileName(string $domain): string
    {
        $safe = preg_replace('/[^a-z0-9.\-]/', '', strtolower($domain));

        return trim($safe, '.') . '.conf';
    }

    public function domainFromFileName(string $fileName): ?string
    {
        if (! str_ends_with($fileName, '.conf')) {
            return null;
        }

        $domain = substr($fileName, 0, -5);

        return $this->isValidDomain($domain) ? $domain : null;
    }

    public function isManaged(string $config): bool
    {
        return str_starts_with($config, self::MARKER);
    }

    public function servesAcmeChallenge(string $config): bool
    {
        return str_contains($config, self::ACME_LOCATION)
            && str_contains($config, 'root ' . $this->webroot() . ';');
    }

    public function hasServerNameConflict(string $nginxOutput, string $domain): bool
    {
        return str_contains($nginxOutput, 'conflicting server name "' . $domain . '"');
    }

    public function maps(): string
    {
        return $this->render(
            $this->block('map $http_upgrade ' . self::CONNECTION_VARIABLE, [
                'default upgrade;',
                "'' close;",
            ]),
        );
    }

    public function httpProxy(string $domain, string $host, int $port, bool $withAcme = false): string
    {
        return $this->render(
            $this->block('server', [
                'listen 80;',
                'listen [::]:80;',
                "server_name {$domain};",
                ...($withAcme ? ['', ...$this->acmeLocation()] : []),
                '',
                ...$this->block('location /', $this->proxyDirectives($host, $port)),
            ]),
        );
    }

    public function httpsProxy(string $domain, string $host, int $port, string $certPath, string $keyPath, bool $withAcme = false): string
    {
        $http2 = (bool) config('reverse-proxy.nginx.http2_directive');
        $listen = $http2 ? 'ssl' : 'ssl http2';

        $tls = [
            "listen 443 {$listen};",
            "listen [::]:443 {$listen};",
            ...($http2 ? ['http2 on;'] : []),
            "server_name {$domain};",
            '',
            'ssl_certificate ' . $this->sanitizePath($certPath) . ';',
            'ssl_certificate_key ' . $this->sanitizePath($keyPath) . ';',
            'ssl_session_cache shared:pelican_proxy_ssl:10m;',
            'ssl_session_timeout 1d;',
            'ssl_session_tickets off;',
            'ssl_protocols TLSv1.2 TLSv1.3;',
            'ssl_prefer_server_ciphers off;',
        ];

        if (config('reverse-proxy.proxy.hsts')) {
            $tls[] = 'add_header Strict-Transport-Security "max-age=31536000; includeSubDomains" always;';
        }

        return $this->render(
            $this->block('server', [
                'listen 80;',
                'listen [::]:80;',
                "server_name {$domain};",
                ...($withAcme ? ['', ...$this->acmeLocation()] : []),
                '',
                ...$this->block('location /', ['return 301 https://$host$request_uri;']),
            ]),
            $this->block('server', [
                ...$tls,
                '',
                ...$this->block('location /', $this->proxyDirectives($host, $port)),
            ]),
        );
    }

    /** @return string[] */
    private function acmeLocation(): array
    {
        return $this->block(self::ACME_LOCATION, [
            'root ' . $this->webroot() . ';',
            'default_type "text/plain";',
            'try_files $uri =404;',
        ]);
    }

    /** @return string[] */
    private function proxyDirectives(string $host, int $port): array
    {
        $upstream = filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) ? "[{$host}]" : $host;

        $lines = [
            "proxy_pass http://{$upstream}:{$port};",
            'proxy_http_version 1.1;',
            'proxy_set_header Host $host;',
            'proxy_set_header X-Real-IP $remote_addr;',
            'proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;',
            'proxy_set_header X-Forwarded-Proto $scheme;',
            'proxy_set_header X-Forwarded-Host $host;',
        ];

        if (config('reverse-proxy.proxy.websockets')) {
            $lines[] = 'proxy_set_header Upgrade $http_upgrade;';
            $lines[] = 'proxy_set_header Connection ' . self::CONNECTION_VARIABLE . ';';
            $lines[] = 'proxy_read_timeout 86400s;';
            $lines[] = 'proxy_send_timeout 86400s;';
        }

        $extra = trim((string) config('reverse-proxy.proxy.extra_location_directives'));
        if ($extra !== '') {
            foreach (preg_split('/\r\n|\r|\n/', $extra) as $line) {
                if (trim($line) !== '') {
                    $lines[] = trim($line);
                }
            }
        }

        return $lines;
    }

    /**
     * @param  string[]  $lines
     * @return string[]
     */
    private function block(string $header, array $lines): array
    {
        return [
            "{$header} {",
            ...array_map(fn (string $line) => $line === '' ? '' : '    ' . $line, $lines),
            '}',
        ];
    }

    /** @param  string[]  ...$blocks */
    private function render(array ...$blocks): string
    {
        return self::MARKER . "\n\n" . implode("\n\n", array_map(fn (array $block) => implode("\n", $block), $blocks)) . "\n";
    }

    private function webroot(): string
    {
        return $this->sanitizePath(rtrim((string) config('reverse-proxy.letsencrypt.webroot'), '/'));
    }

    private function sanitizePath(string $path): string
    {
        return preg_replace('/[^A-Za-z0-9._\/\-]/', '', $path);
    }
}
