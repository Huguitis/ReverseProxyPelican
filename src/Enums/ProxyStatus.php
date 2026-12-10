<?php

namespace ReverseProxy\Enums;

use App\Enums\TablerIcon;
use BackedEnum;
use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasIcon;
use Filament\Support\Contracts\HasLabel;

enum ProxyStatus: string implements HasColor, HasIcon, HasLabel
{
    case Pending = 'pending';
    case Active = 'active';
    case Failed = 'failed';
    case Orphaned = 'orphaned';

    public function getLabel(): string
    {
        return trans('reverse-proxy::strings.status_values.' . $this->value);
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Pending => 'warning',
            self::Active => 'success',
            self::Failed => 'danger',
            self::Orphaned => 'gray',
        };
    }

    public function getIcon(): BackedEnum
    {
        return match ($this) {
            self::Pending => TablerIcon::Clock,
            self::Active => TablerIcon::CircleCheck,
            self::Failed => TablerIcon::AlertCircle,
            self::Orphaned => TablerIcon::Unlink,
        };
    }
}
