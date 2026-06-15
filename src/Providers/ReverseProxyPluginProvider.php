<?php

namespace ReverseProxy\Providers;

use App\Enums\TabPosition;
use App\Filament\Admin\Resources\Servers\Pages\EditServer;
use App\Filament\Admin\Resources\Servers\ServerResource;
use App\Models\Server;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Support\ServiceProvider;
use ReverseProxy\Filament\Admin\Resources\Servers\RelationManagers\ServerProxyRelationManager;
use ReverseProxy\Models\ServerProxy;

class ReverseProxyPluginProvider extends ServiceProvider
{
    public function register(): void
    {
        ServerResource::registerCustomRelations(ServerProxyRelationManager::class);

        EditServer::registerCustomTabs(
            TabPosition::After,
            Tab::make('reverse_proxy')
                ->label(fn () => trans_choice('reverse-proxy::strings.proxy', 2))
                ->icon('tabler-route')
                ->schema([
                    TextInput::make('proxy_limit')
                        ->label(fn () => trans('reverse-proxy::strings.limit'))
                        ->helperText(fn () => trans('reverse-proxy::strings.limit_help'))
                        ->numeric()
                        ->required()
                        ->minValue(0)
                        ->default(0)
                        ->suffixIcon('tabler-route'),
                ]),
        );
    }

    public function boot(): void
    {
        Server::resolveRelationUsing(
            'serverProxies',
            fn (Server $server) => $server->hasMany(ServerProxy::class, 'server_id', 'id'),
        );

        Server::deleting(function (Server $server) {
            /** @phpstan-ignore property.notFound */
            foreach ($server->serverProxies as $proxy) {
                try {
                    $proxy->delete();
                } catch (\Throwable $exception) {
                    report($exception);
                }
            }
        });
    }
}
