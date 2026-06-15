<?php

return [
    'proxy' => 'Reverse Proxy|Reverse Proxies',
    'no_proxies' => 'No reverse proxies',
    'create_proxy' => 'Create proxy',

    'limit' => 'Limit',
    'limit_help' => 'Maximum number of reverse proxies this server may create. 0 disables the feature for this server.',
    'limit_reached' => 'Proxy limit reached',
    'limit_zero' => 'Reverse proxies are disabled for this server (limit is 0). An admin can raise the limit.',

    'domain' => 'Domain',
    'domain_help' => 'The (sub)domain that should point to this server. Its DNS A/AAAA record must already resolve to this panel/proxy host.',
    'allocation' => 'Allocation',
    'target' => 'Target',
    'created_at' => 'Created at',
    'resync' => 'Re-sync',

    'ssl_mode' => 'SSL mode',
    'ssl' => [
        'none' => 'None (HTTP only)',
        'letsencrypt' => "Let's Encrypt (automatic)",
        'manual' => 'Manual (paste certificate)',
    ],
    'ssl_certificate' => 'SSL certificate',
    'ssl_certificate_help' => 'PEM encoded full chain certificate, including the -----BEGIN CERTIFICATE----- lines.',
    'ssl_key' => 'SSL private key',
    'ssl_key_help' => 'PEM encoded private key, including the -----BEGIN PRIVATE KEY----- lines. It is written with 0600 permissions and never stored in the database.',

    'settings' => [
        'sites_path' => 'Nginx sites path',
        'sites_path_help' => 'Directory the per-proxy vhost files are written to. Include it from your http {} block, e.g. include /etc/nginx/pelican-proxy/sites/*.conf;',
        'certs_path' => 'Certificate path',
        'reload_command' => 'Nginx reload command',
        'test_command' => 'Nginx test command',
        'letsencrypt' => "Enable Let's Encrypt",
        'letsencrypt_email' => "Let's Encrypt e-mail",
        'letsencrypt_webroot' => 'ACME webroot',
    ],

    'notifications' => [
        'created' => 'Proxy created',
        'deleted' => 'Proxy deleted',
        'resynced' => 'Proxy re-synced',
        'failed' => 'Could not apply the proxy configuration',
        'failed_generic' => 'Something went wrong applying the configuration. Please try again, or ask an administrator to check the panel logs for details.',
    ],
];
