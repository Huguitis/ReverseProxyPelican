<?php

namespace ReverseProxy\Enums;

use App\Enums\TablerIcon;
use BackedEnum;
use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasIcon;
use Filament\Support\Contracts\HasLabel;

enum SslMode: string implements HasColor, HasIcon, HasLabel
{
    /** Plain HTTP only, no certificate. */
    case None = 'none';

    /** Obtain & auto-renew a certificate through Let's Encrypt (certbot). */
    case LetsEncrypt = 'letsencrypt';

    /** Use a certificate + private key supplied by the user. */
    case Manual = 'manual';

    public static function fromState(mixed $state): ?self
    {
        return $state instanceof self ? $state : self::tryFrom((string) $state);
    }

    public function getLabel(): string
    {
        return trans('reverse-proxy::strings.ssl.' . $this->value);
    }

    public function getColor(): string
    {
        return match ($this) {
            self::None => 'gray',
            self::LetsEncrypt => 'success',
            self::Manual => 'info',
        };
    }

    public function getIcon(): BackedEnum
    {
        return match ($this) {
            self::None => TablerIcon::LockOpen,
            self::LetsEncrypt => TablerIcon::Lock,
            self::Manual => TablerIcon::Certificate,
        };
    }

    public function usesSsl(): bool
    {
        return $this !== self::None;
    }
}
