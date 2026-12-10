<?php

namespace ReverseProxy\Services;

use ReverseProxy\Support\NginxConfigBuilder;

class NginxSiteScanner
{
    private const MAX_DEPTH = 10;

    private const CATCH_ALL_PROBE = 'pelican-reverse-proxy-probe.invalid';

    public function __construct(private readonly NginxConfigBuilder $builder) {}

    public function findConflict(string $domain): ?string
    {
        foreach ($this->serverNames() as $name) {
            if ($this->matches($name, $domain)) {
                return $name;
            }
        }

        return null;
    }

    /** @return string[] */
    public function serverNames(): array
    {
        $main = (string) config('reverse-proxy.nginx.main_config', '/etc/nginx/nginx.conf');

        if (! is_readable($main)) {
            return [];
        }

        $names = [];
        $visited = [];

        $this->collect($main, dirname($main), $names, $visited, 0);

        return array_values(array_unique($names));
    }

    /**
     * @param  string[]  $names
     * @param  array<string, bool>  $visited
     */
    private function collect(string $file, string $prefix, array &$names, array &$visited, int $depth): void
    {
        $path = realpath($file);

        if ($path === false || isset($visited[$path]) || $depth > self::MAX_DEPTH || $this->isOwnFile($path)) {
            return;
        }

        $visited[$path] = true;

        $contents = @file_get_contents($path);

        if ($contents === false || $this->builder->isManaged($contents)) {
            return;
        }

        $contents = preg_replace('/(^|\s)#[^\n]*/', '$1', $contents);

        if (preg_match_all('/(?:^|[\s;{}])server_name\s+([^;]+);/', $contents, $matches)) {
            foreach ($matches[1] as $list) {
                foreach (preg_split('/\s+/', trim($list)) as $name) {
                    $name = trim($name, '"\'');

                    if ($name !== '' && $name !== '_' && (str_starts_with($name, '~') || ! str_contains($name, '$'))) {
                        $names[] = $name;
                    }
                }
            }
        }

        if (preg_match_all('/(?:^|[\s;{}])include\s+([^;]+);/', $contents, $matches)) {
            foreach ($matches[1] as $pattern) {
                $pattern = trim($pattern, " \t\r\n\"'");

                if (! str_starts_with($pattern, '/')) {
                    $pattern = $prefix . '/' . $pattern;
                }

                foreach (glob($pattern) ?: [] as $included) {
                    if (is_file($included)) {
                        $this->collect($included, $prefix, $names, $visited, $depth + 1);
                    }
                }
            }
        }
    }

    private function matches(string $name, string $domain): bool
    {
        if (str_starts_with($name, '~')) {
            $pattern = '#' . str_replace('#', '\#', substr($name, 1)) . '#i';

            return @preg_match($pattern, $domain) === 1 && @preg_match($pattern, self::CATCH_ALL_PROBE) !== 1;
        }

        $name = strtolower($name);

        if (str_starts_with($name, '*.')) {
            return str_ends_with($domain, substr($name, 1));
        }

        if (str_starts_with($name, '.')) {
            return $domain === substr($name, 1) || str_ends_with($domain, $name);
        }

        if (str_ends_with($name, '.*')) {
            return str_starts_with($domain, substr($name, 0, -1));
        }

        return $this->builder->normaliseDomain($name) === $domain;
    }

    private function isOwnFile(string $path): bool
    {
        $sites = realpath(rtrim((string) config('reverse-proxy.nginx.sites_path'), '/'));

        return $sites !== false && str_starts_with($path, $sites . '/');
    }
}
