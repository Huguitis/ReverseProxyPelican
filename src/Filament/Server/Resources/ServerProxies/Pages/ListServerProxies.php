<?php

namespace ReverseProxy\Filament\Server\Resources\ServerProxies\Pages;

use Filament\Resources\Pages\ListRecords;
use ReverseProxy\Filament\Server\Resources\ServerProxies\ServerProxyResource;

class ListServerProxies extends ListRecords
{
    protected static string $resource = ServerProxyResource::class;

    public function getBreadcrumbs(): array
    {
        return [];
    }
}
