<?php

namespace ReverseProxy\Enums;

use Filament\Support\Contracts\HasLabel;

enum SslMode: string implements HasLabel
{
    /** Plain HTTP only, no certificate. */
    case None = 'none';

    /** Obtain & auto-renew a certificate through Let's Encrypt (certbot). */
    case LetsEncrypt = 'letsencrypt';

    /** Use a certificate + private key supplied by the user. */
    case Manual = 'manual';

    public function getLabel(): string
    {
        return match ($this) {
            self::None => trans('reverse-proxy::strings.ssl.none'),
            self::LetsEncrypt => trans('reverse-proxy::strings.ssl.letsencrypt'),
            self::Manual => trans('reverse-proxy::strings.ssl.manual'),
        };
    }

    public function usesSsl(): bool
    {
        return $this !== self::None;
    }
}
