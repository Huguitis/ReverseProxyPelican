<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Nginx
    |--------------------------------------------------------------------------
    |
    | The plugin renders one Nginx `server { ... }` file per proxy into
    | `sites_path` and then validates + reloads Nginx. `sites_path` should be a
    | dedicated directory that is pulled into your `http { ... }` block, e.g.:
    |
    |     include /etc/nginx/pelican-proxy/sites/*.conf;
    |
    */
    'nginx' => [
        'sites_path' => env('REVERSE_PROXY_SITES_PATH', '/etc/nginx/pelican-proxy/sites'),
        'certs_path' => env('REVERSE_PROXY_CERTS_PATH', '/etc/nginx/pelican-proxy/certs'),
        'test_command' => env('REVERSE_PROXY_TEST_COMMAND', 'nginx -t'),
        'reload_command' => env('REVERSE_PROXY_RELOAD_COMMAND', 'nginx -s reload'),

        // Read to reject domains that another site on this host already serves.
        'main_config' => env('REVERSE_PROXY_NGINX_CONFIG', '/etc/nginx/nginx.conf'),
        'command_timeout' => (int) env('REVERSE_PROXY_COMMAND_TIMEOUT', 120),

        // Nginx 1.25.1+ uses `http2 on;` instead of `listen ... http2`.
        'http2_directive' => filter_var(env('REVERSE_PROXY_HTTP2_DIRECTIVE', false), FILTER_VALIDATE_BOOLEAN),
    ],

    'proxy' => [
        'websockets' => filter_var(env('REVERSE_PROXY_WEBSOCKETS', true), FILTER_VALIDATE_BOOLEAN),
        'extra_location_directives' => env('REVERSE_PROXY_EXTRA_LOCATION', ''),
        'hsts' => filter_var(env('REVERSE_PROXY_HSTS', false), FILTER_VALIDATE_BOOLEAN),
    ],

    /*
    |--------------------------------------------------------------------------
    | Domains
    |--------------------------------------------------------------------------
    |
    | `allowed` and `blocked` take comma separated domains. An entry matches
    | the domain itself and every subdomain of it. When `allowed` is empty any
    | domain may be used. With `dns_check` the domain must resolve before a
    | proxy is created, and to one of `public_ips` when that list is set.
    |
    */
    'domains' => [
        'allowed' => array_values(array_filter(array_map('trim', explode(',', (string) env('REVERSE_PROXY_ALLOWED_DOMAINS'))))),
        'blocked' => array_values(array_filter(array_map('trim', explode(',', (string) env('REVERSE_PROXY_BLOCKED_DOMAINS'))))),
        'dns_check' => filter_var(env('REVERSE_PROXY_DNS_CHECK', true), FILTER_VALIDATE_BOOLEAN),
        'public_ips' => array_values(array_filter(array_map('trim', explode(',', (string) env('REVERSE_PROXY_PUBLIC_IPS'))))),
    ],

    /*
    |--------------------------------------------------------------------------
    | Let's Encrypt (certbot)
    |--------------------------------------------------------------------------
    |
    | Certificates are obtained with certbot in webroot mode, so renewals are
    | handled by certbot's own timer. The setup script installs a deploy hook
    | that reloads Nginx after every renewal.
    |
    */
    'letsencrypt' => [
        'enabled' => filter_var(env('REVERSE_PROXY_LETSENCRYPT', false), FILTER_VALIDATE_BOOLEAN),
        'email' => env('REVERSE_PROXY_LETSENCRYPT_EMAIL'),
        'webroot' => env('REVERSE_PROXY_LETSENCRYPT_WEBROOT', '/var/www/letsencrypt'),
        'live_path' => env('REVERSE_PROXY_LETSENCRYPT_LIVE', '/etc/letsencrypt/live'),
        'certbot' => env('REVERSE_PROXY_CERTBOT', 'certbot'),
        'staging' => filter_var(env('REVERSE_PROXY_LETSENCRYPT_STAGING', false), FILTER_VALIDATE_BOOLEAN),
        'delete_on_remove' => filter_var(env('REVERSE_PROXY_LETSENCRYPT_DELETE', false), FILTER_VALIDATE_BOOLEAN),
    ],

    'certificates' => [
        // Address used to read the certificate Nginx is actually serving.
        'probe_host' => env('REVERSE_PROXY_PROBE_HOST', '127.0.0.1'),
        'expiry_warning_days' => (int) env('REVERSE_PROXY_EXPIRY_WARNING_DAYS', 14),
    ],
];
