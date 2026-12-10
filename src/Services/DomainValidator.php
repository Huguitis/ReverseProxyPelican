<?php

namespace ReverseProxy\Services;

use App\Models\Node;
use ReverseProxy\Exceptions\ProxyException;
use ReverseProxy\Models\ServerProxy;
use ReverseProxy\Support\NginxConfigBuilder;

class DomainValidator
{
    public function __construct(
        private readonly NginxConfigBuilder $builder,
        private readonly NginxSiteScanner $sites,
    ) {}

    public function validate(string $domain, ?ServerProxy $ignore = null): string
    {
        $domain = $this->builder->validateDomain($domain);

        $this->assertNotReserved($domain);
        $this->assertPermitted($domain);
        $this->assertAvailable($domain, $ignore);
        $this->assertNotServedByNginx($domain);
        $this->assertResolves($domain);

        return $domain;
    }

    private function assertNotReserved(string $domain): void
    {
        $reserved = Node::query()
            ->pluck('fqdn')
            ->push(parse_url((string) config('app.url'), PHP_URL_HOST))
            ->filter()
            ->map(fn (string $host) => $this->builder->normaliseDomain($host));

        if ($reserved->contains($domain)) {
            throw new ProxyException(trans('reverse-proxy::strings.errors.domain_reserved'));
        }
    }

    private function assertPermitted(string $domain): void
    {
        foreach ((array) config('reverse-proxy.domains.blocked', []) as $entry) {
            if ($this->matches($domain, $entry)) {
                throw new ProxyException(trans('reverse-proxy::strings.errors.domain_blocked', ['domain' => $domain]));
            }
        }

        $allowed = array_filter((array) config('reverse-proxy.domains.allowed', []));

        if ($allowed === []) {
            return;
        }

        foreach ($allowed as $entry) {
            if ($this->matches($domain, $entry)) {
                return;
            }
        }

        throw new ProxyException(trans('reverse-proxy::strings.errors.domain_not_allowed', [
            'allowed' => implode(', ', array_map(fn (string $entry) => $this->suffix($entry), $allowed)),
        ]));
    }

    private function assertAvailable(string $domain, ?ServerProxy $ignore): void
    {
        $taken = ServerProxy::query()
            ->where('domain', $domain)
            ->when($ignore, fn ($query) => $query->whereKeyNot($ignore->getKey()))
            ->exists();

        if ($taken) {
            throw new ProxyException(trans('reverse-proxy::strings.errors.domain_taken', ['domain' => $domain]));
        }
    }

    private function assertNotServedByNginx(string $domain): void
    {
        $name = $this->sites->findConflict($domain);

        if ($name !== null) {
            throw new ProxyException(trans('reverse-proxy::strings.errors.domain_in_nginx', ['domain' => $domain, 'name' => $name]));
        }
    }

    private function assertResolves(string $domain): void
    {
        if (! config('reverse-proxy.domains.dns_check')) {
            return;
        }

        $resolved = $this->resolve($domain);

        if ($resolved === []) {
            throw new ProxyException(trans('reverse-proxy::strings.errors.domain_unresolved', ['domain' => $domain]));
        }

        $expected = array_values(array_filter(array_map(
            fn (string $ip) => $this->normaliseIp($ip),
            (array) config('reverse-proxy.domains.public_ips', []),
        )));

        if ($expected !== [] && array_intersect($resolved, $expected) === []) {
            throw new ProxyException(trans('reverse-proxy::strings.errors.domain_wrong_target', [
                'domain' => $domain,
                'found' => implode(', ', $resolved),
                'expected' => implode(', ', $expected),
            ]));
        }
    }

    /** @return string[] */
    private function resolve(string $domain): array
    {
        $ipv4 = @gethostbynamel($domain) ?: [];
        $ipv6 = array_column(@dns_get_record($domain, DNS_AAAA) ?: [], 'ipv6');

        return array_values(array_unique(array_filter(array_map(
            fn (string $ip) => $this->normaliseIp($ip),
            [...$ipv4, ...$ipv6],
        ))));
    }

    private function normaliseIp(string $ip): ?string
    {
        $packed = @inet_pton(trim($ip));

        return $packed === false ? null : inet_ntop($packed);
    }

    private function matches(string $domain, string $entry): bool
    {
        $suffix = $this->suffix($entry);

        return $suffix !== '' && ($domain === $suffix || str_ends_with($domain, '.' . $suffix));
    }

    private function suffix(string $entry): string
    {
        return $this->builder->normaliseDomain(ltrim(trim($entry), '*.'));
    }
}
