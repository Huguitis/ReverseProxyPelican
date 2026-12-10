<?php

namespace ReverseProxy\Providers;

use App\Enums\TabPosition;
use App\Enums\TablerIcon;
use App\Filament\Admin\Resources\Servers\Pages\EditServer;
use App\Filament\Admin\Resources\Servers\ServerResource;
use App\Models\Role;
use App\Models\Server;
use App\Models\Subuser;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Events\LocaleUpdated;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;
use ReverseProxy\Console\Commands\CheckProxyCertificatesCommand;
use ReverseProxy\Console\Commands\ReconcileProxiesCommand;
use ReverseProxy\Enums\ProxyPermission;
use ReverseProxy\Filament\Admin\Resources\Servers\RelationManagers\ServerProxyRelationManager;
use ReverseProxy\Jobs\ReconcileProxies;
use ReverseProxy\Models\ServerProxy;
use ReverseProxy\Policies\ServerProxyPolicy;
use ReverseProxy\Services\ProxyManager;
use Throwable;

class ReverseProxyPluginProvider extends ServiceProvider
{
    public function register(): void
    {
        ServerResource::registerCustomRelations(ServerProxyRelationManager::class);

        EditServer::registerCustomTabs(
            TabPosition::After,
            Tab::make('reverse_proxy')
                ->label(fn () => trans_choice('reverse-proxy::strings.proxy', 2))
                ->icon(TablerIcon::Route)
                ->schema([
                    TextInput::make('proxy_limit')
                        ->label(fn () => trans('reverse-proxy::strings.limit'))
                        ->helperText(fn () => trans('reverse-proxy::strings.limit_help'))
                        ->numeric()
                        ->required()
                        ->minValue(0)
                        ->default(0)
                        ->suffixIcon(TablerIcon::Route),
                ]),
        );

        Subuser::registerCustomPermissions(
            name: ProxyPermission::GROUP,
            permissions: ProxyPermission::actions(),
            translationPrefix: 'reverse-proxy::strings.permissions',
            icon: TablerIcon::Route,
            hidden: false,
        );

        Role::registerCustomDefaultPermissions(ProxyPermission::ADMIN_MODEL);
        Role::registerCustomModelIcon(ProxyPermission::ADMIN_MODEL, TablerIcon::Route);
    }

    public function boot(): void
    {
        Gate::policy(ServerProxy::class, ServerProxyPolicy::class);

        Server::resolveRelationUsing(
            'serverProxies',
            fn (Server $server) => $server->hasMany(ServerProxy::class, 'server_id', 'id'),
        );

        Server::deleting(function (Server $server) {
            $manager = $this->app->make(ProxyManager::class);

            ServerProxy::query()->where('server_id', $server->id)->lazyById()->each(function (ServerProxy $proxy) use ($manager) {
                try {
                    $manager->delete($proxy, force: true);
                } catch (Throwable $exception) {
                    report($exception);
                }
            });
        });

        Server::updated(function (Server $server) {
            if ($server->wasChanged(['node_id', 'allocation_id'])) {
                ReconcileProxies::dispatch($server->id)->afterCommit();
            }
        });

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
            $schedule->command(ReconcileProxiesCommand::class)->everyFiveMinutes()->withoutOverlapping();
            $schedule->command(CheckProxyCertificatesCommand::class)->dailyAt('04:30')->withoutOverlapping();
        });

        $this->registerActivityTranslations();
    }

    private function registerActivityTranslations(): void
    {
        $register = function (string $locale) {
            $translator = $this->app->make('translator');
            $lines = $translator->get('reverse-proxy::activity', [], $locale, false);

            if (! is_array($lines)) {
                return;
            }

            $translator->load('*', 'activity', $locale);
            $translator->addLines(Arr::dot(['activity' => $lines]), $locale);
        };

        $register((string) config('app.fallback_locale', 'en'));
        $register($this->app->getLocale());

        Event::listen(LocaleUpdated::class, fn (LocaleUpdated $event) => $register($event->locale));
    }
}
