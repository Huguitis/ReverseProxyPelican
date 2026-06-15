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
    | The panel's web user (usually `www-data`) needs write access to
    | `sites_path` and `certs_path`, and permission to run the reload/test
    | commands (see the README for the recommended sudoers rule).
    |
    */
    'nginx' => [
        'sites_path' => env('REVERSE_PROXY_SITES_PATH', '/etc/nginx/pelican-proxy/sites'),
        'certs_path' => env('REVERSE_PROXY_CERTS_PATH', '/etc/nginx/pelican-proxy/certs'),

        // Command used to validate the configuration before every reload.
        'test_command' => env('REVERSE_PROXY_TEST_COMMAND', 'nginx -t'),

        // Command used to apply a new/updated configuration.
        'reload_command' => env('REVERSE_PROXY_RELOAD_COMMAND', 'nginx -s reload'),

        // Max seconds any shell command (test/reload/certbot) may run.
        'command_timeout' => (int) env('REVERSE_PROXY_COMMAND_TIMEOUT', 120),
    ],

    /*
    |--------------------------------------------------------------------------
    | Proxy behaviour
    |--------------------------------------------------------------------------
    */
    'proxy' => [
        // Forward WebSocket upgrade headers (needed by most game-server web
        // panels, query maps, voice, etc.).
        'websockets' => filter_var(env('REVERSE_PROXY_WEBSOCKETS', true), FILTER_VALIDATE_BOOLEAN),

        // Extra directives injected into every `location / { ... }` block.
        'extra_location_directives' => env('REVERSE_PROXY_EXTRA_LOCATION', ''),

        // Send an HSTS header on SSL vhosts.
        'hsts' => filter_var(env('REVERSE_PROXY_HSTS', false), FILTER_VALIDATE_BOOLEAN),
    ],

    /*
    |--------------------------------------------------------------------------
    | Let's Encrypt (certbot)
    |--------------------------------------------------------------------------
    |
    | Certificates are obtained with certbot in webroot mode so that renewals
    | keep working through certbot's own systemd timer / cron — the panel only
    | provisions the vhost. The HTTP vhost serves the ACME challenge from
    | `webroot`, which certbot writes the challenge files into.
    |
    */
    'letsencrypt' => [
        'enabled' => filter_var(env('REVERSE_PROXY_LETSENCRYPT', false), FILTER_VALIDATE_BOOLEAN),
        'email' => env('REVERSE_PROXY_LETSENCRYPT_EMAIL'),
        'webroot' => env('REVERSE_PROXY_LETSENCRYPT_WEBROOT', '/var/www/letsencrypt'),

        // Where certbot stores issued certificates (the `live` directory).
        'live_path' => env('REVERSE_PROXY_LETSENCRYPT_LIVE', '/etc/letsencrypt/live'),

        // certbot binary (use a full path or a sudo wrapper if required).
        'certbot' => env('REVERSE_PROXY_CERTBOT', 'certbot'),

        // Use the Let's Encrypt staging endpoint while testing to avoid rate
        // limits. Set REVERSE_PROXY_LETSENCRYPT_STAGING=true to enable.
        'staging' => filter_var(env('REVERSE_PROXY_LETSENCRYPT_STAGING', false), FILTER_VALIDATE_BOOLEAN),

        // Run `certbot delete` for the domain when a proxy is removed.
        'delete_on_remove' => filter_var(env('REVERSE_PROXY_LETSENCRYPT_DELETE', false), FILTER_VALIDATE_BOOLEAN),
    ],
];
