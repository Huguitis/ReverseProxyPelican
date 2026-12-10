<?php

namespace ReverseProxy\Filament\Server\Resources\ServerProxies;

use App\Enums\TablerIcon;
use App\Models\Server;
use App\Traits\Filament\BlockAccessInConflict;
use App\Traits\Filament\HasLimitBadge;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Table;
use ReverseProxy\Filament\Components\ProxyActions;
use ReverseProxy\Filament\Components\ProxyForm;
use ReverseProxy\Filament\Components\ProxyTable;
use ReverseProxy\Filament\Server\Resources\ServerProxies\Pages\ListServerProxies;
use ReverseProxy\Models\ServerProxy;
use ReverseProxy\Services\ProxyManager;

class ServerProxyResource extends Resource
{
    use BlockAccessInConflict {
        canAccess as protected canAccessUnlessInConflict;
    }
    use HasLimitBadge;

    protected static ?string $model = ServerProxy::class;

    protected static ?int $navigationSort = 30;

    protected static string|BackedEnum|null $navigationIcon = TablerIcon::Route;

    public static function canAccess(): bool
    {
        return static::canAccessUnlessInConflict()
            && app(ProxyManager::class)->eligibleAllocations(static::server())->isNotEmpty();
    }

    public static function getNavigationLabel(): string
    {
        return trans_choice('reverse-proxy::strings.proxy', 2);
    }

    public static function getModelLabel(): string
    {
        return trans_choice('reverse-proxy::strings.proxy', 1);
    }

    public static function getPluralModelLabel(): string
    {
        return trans_choice('reverse-proxy::strings.proxy', 2);
    }

    protected static function getBadgeCount(): int
    {
        return ServerProxy::query()->where('server_id', static::server()->id)->count();
    }

    protected static function getBadgeLimit(): int
    {
        return (int) (static::server()->proxy_limit ?? 0);
    }

    protected static function limitReached(): bool
    {
        return static::getBadgeCount() >= static::getBadgeLimit();
    }

    public static function table(Table $table): Table
    {
        return ProxyTable::configure($table, static::server()->id)
            ->recordActions([
                ProxyActions::edit(),
                ProxyActions::resync(),
                ProxyActions::delete(),
            ])
            ->toolbarActions([
                ProxyActions::create(fn () => static::server(), enforceLimit: true)
                    ->tooltip(fn () => static::limitReached() ? trans('reverse-proxy::strings.limit_reached') : trans('reverse-proxy::strings.create_proxy'))
                    ->disabled(fn () => static::limitReached())
                    ->color(fn () => static::limitReached() ? 'danger' : 'primary'),
            ])
            ->emptyStateDescription(fn () => static::getBadgeLimit() === 0 ? trans('reverse-proxy::strings.limit_zero') : null);
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components(ProxyForm::components(static::server()));
    }

    public static function getPages(): array
    {
        return [
            'index' => ListServerProxies::route('/'),
        ];
    }

    private static function server(): Server
    {
        /** @var Server */
        return Filament::getTenant();
    }
}
