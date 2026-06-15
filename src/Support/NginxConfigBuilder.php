<?php

namespace ReverseProxy\Support;

use InvalidArgumentException;

class NginxConfigBuilder
{
    public function validateDomain(string $domain): string
    {
        $domain = strtolower(trim($domain));

        $pattern = '/^(?=.{1,253}$)(?!-)[a-z0-9-]{1,63}(?<!-)(\.(?!-)[a-z0-9-]{1,63}(?<!-))+$/';

        if (! preg_match($pattern, $domain)) {
            throw new InvalidArgumentException("\"{$domain}\" is not a valid domain name.");
        }

        return $domain;
    }

    public function validateHost(string $host): string
    {
        $host = trim($host);

        if (in_array($host, ['0.0.0.0', '::'], true)) {
            throw new InvalidArgumentException("Cannot proxy to the wildcard address \"{$host}\". Pick an allocation with a routable IP or set an alias on it.");
        }

        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return $host;
        }

        if (preg_match('/^(?=.{1,253}$)(?!-)[a-z0-9-]{1,63}(?<!-)(\.(?!-)[a-z0-9-]{1,63}(?<!-))*$/i', $host)) {
            return $host;
        }

        throw new InvalidArgumentException("\"{$host}\" is not a valid upstream host.");
    }

    public function validatePort(int $port): int
    {
        if ($port < 1 || $port > 65535) {
            throw new InvalidArgumentException("\"{$port}\" is not a valid port.");
        }

        return $port;
    }

    public function fileName(string $domain): string
    {
        $safe = preg_replace('/[^a-z0-9.\-]/', '', strtolower($domain));

        return trim($safe, '.') . '.conf';
    }

    public function httpProxy(string $domain, string $host, int $port, bool $withAcme = false): string
    {
        $acme = $withAcme ? $this->acmeLocation() : '';

        return <<<NGINX
        # Managed by the Pelican Reverse Proxy plugin. Do not edit by hand.
        server {
            listen 80;
            listen [::]:80;
            server_name {$domain};
        {$acme}
            location / {
        {$this->locationBody($host, $port)}
            }
        }
        NGINX;
    }

    public function httpsProxy(string $domain, string $host, int $port, string $certPath, string $keyPath, bool $withAcme = false): string
    {
        $acme = $withAcme ? $this->acmeLocation() : '';
        $hsts = config('reverse-proxy.proxy.hsts')
            ? "        add_header Strict-Transport-Security \"max-age=31536000; includeSubDomains\" always;\n"
            : '';

        return <<<NGINX
        # Managed by the Pelican Reverse Proxy plugin. Do not edit by hand.
        server {
            listen 80;
            listen [::]:80;
            server_name {$domain};
        {$acme}
            location / {
                return 301 https://\$host\$request_uri;
            }
        }

        server {
            listen 443 ssl http2;
            listen [::]:443 ssl http2;
            server_name {$domain};

            ssl_certificate {$certPath};
            ssl_certificate_key {$keyPath};
            ssl_session_cache shared:SSL:10m;
            ssl_session_timeout 1d;
            ssl_protocols TLSv1.2 TLSv1.3;
            ssl_prefer_server_ciphers off;
        {$hsts}{$acme}
            location / {
        {$this->locationBody($host, $port)}
            }
        }
        NGINX;
    }

    private function acmeLocation(): string
    {
        $webroot = $this->sanitizePath((string) config('reverse-proxy.letsencrypt.webroot'));

        return <<<NGINX

            location ^~ /.well-known/acme-challenge/ {
                root {$webroot};
                default_type "text/plain";
                try_files \$uri =404;
            }

        NGINX;
    }

    private function locationBody(string $host, int $port): string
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
            $lines[] = 'proxy_set_header Connection "upgrade";';
            $lines[] = 'proxy_read_timeout 86400s;';
            $lines[] = 'proxy_send_timeout 86400s;';
        }

        $extra = trim((string) config('reverse-proxy.proxy.extra_location_directives'));
        if ($extra !== '') {
            foreach (preg_split('/\r\n|\r|\n/', $extra) as $line) {
                $lines[] = trim($line);
            }
        }

        return collect($lines)
            ->map(fn (string $line) => '            ' . $line)
            ->implode("\n");
    }

    private function sanitizePath(string $path): string
    {
        return preg_replace('/[^A-Za-z0-9._\/\-]/', '', $path);
    }
}
