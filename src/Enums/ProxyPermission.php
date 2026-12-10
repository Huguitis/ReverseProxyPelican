<?php

namespace ReverseProxy\Enums;

use Illuminate\Support\Str;

enum ProxyPermission: string
{
    public const GROUP = 'reverse_proxy';

    public const ADMIN_MODEL = 'serverProxy';

    case Read = 'reverse_proxy.read';
    case Create = 'reverse_proxy.create';
    case Update = 'reverse_proxy.update';
    case Delete = 'reverse_proxy.delete';

    /** @return string[] */
    public static function actions(): array
    {
        return array_map(fn (self $permission) => Str::after($permission->value, '.'), self::cases());
    }
}
