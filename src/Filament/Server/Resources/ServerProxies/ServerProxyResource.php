<?php

namespace ReverseProxy\Filament\Server\Resources\ServerProxies;

use App\Models\Server;
use App\Traits\Filament\BlockAccessInConflict;
use App\Traits\Filament\HasLimitBadge;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Exceptions\Halt;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use ReverseProxy\Enums\SslMode;
use ReverseProxy\Filament\Server\Resources\ServerProxies\Pages\ListServerProxies;
use ReverseProxy\Models\ServerProxy;
use ReverseProxy\Services\NginxProxyService;
use ReverseProxy\Services\ProxyProvisioner;
use ReverseProxy\Support\ProxyError;
use Throwable;

class ServerProxyResource extends Resource
{
    use BlockAccessInConflict {
        canAccess as protected canAccessUnlessInConflict;
    }
    use HasLimitBadge;

    protected static ?string $model = ServerProxy::class;

    protected static ?int $navigationSort = 30;

    protected static string|\BackedEnum|null $navigationIcon = 'tabler-route';

    public static function canAccess(): bool
    {
        /** @var Server $server */
        $server = Filament::getTenant();

        return static::canAccessUnlessInConflict()
            && $server->allocation
            && ! in_array($server->allocation->ip, ['0.0.0.0', '::']);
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
        /** @var Server $server */
        $server = Filament::getTenant();

        return $server->serverProxies->count(); // @phpstan-ignore property.notFound
    }

    protected static function getBadgeLimit(): int
    {
        /** @var Server $server */
        $server = Filament::getTenant();

        return $server->proxy_limit ?? 0;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('domain')
                    ->label(trans('reverse-proxy::strings.domain'))
                    ->searchable(),
                TextColumn::make('target')
                    ->label(trans('reverse-proxy::strings.target'))
                    ->state(fn (ServerProxy $proxy) => $proxy->target()),
                TextColumn::make('ssl_mode')
                    ->label(trans('reverse-proxy::strings.ssl_mode'))
                    ->badge(),
                TextColumn::make('created_at')
                    ->label(trans('reverse-proxy::strings.created_at'))
                    ->since()
                    ->sortable(),
            ])
            ->recordActions([
                Action::make('resync')
                    ->label(trans('reverse-proxy::strings.resync'))
                    ->icon('tabler-refresh')
                    ->requiresConfirmation()
                    ->action(function (ServerProxy $proxy, NginxProxyService $nginx) {
                        try {
                            $nginx->resync($proxy);
                        } catch (Throwable $exception) {
                            static::fail($exception);
                        }

                        Notification::make()
                            ->title(trans('reverse-proxy::strings.notifications.resynced'))
                            ->success()
                            ->send();
                    }),
                DeleteAction::make()
                    ->successNotificationTitle(trans('reverse-proxy::strings.notifications.deleted')),
            ])
            ->toolbarActions([
                CreateAction::make()
                    ->icon('tabler-route')
                    ->label(trans('reverse-proxy::strings.create_proxy'))
                    ->tooltip(fn () => static::getBadgeCount() >= static::getBadgeLimit() ? trans('reverse-proxy::strings.limit_reached') : trans('reverse-proxy::strings.create_proxy'))
                    ->disabled(fn () => static::getBadgeCount() >= static::getBadgeLimit())
                    ->color(fn () => static::getBadgeCount() >= static::getBadgeLimit() ? 'danger' : 'primary')
                    ->createAnother(false)
                    ->successNotification(null)
                    ->action(function (array $data, ProxyProvisioner $provisioner) {
                        /** @var Server $server */
                        $server = Filament::getTenant();

                        if (static::getBadgeCount() >= static::getBadgeLimit()) {
                            Notification::make()
                                ->title(trans('reverse-proxy::strings.limit_reached'))
                                ->danger()
                                ->send();

                            throw new Halt();
                        }

                        try {
                            $provisioner->create($server, $data);
                        } catch (Throwable $exception) {
                            static::fail($exception);
                        }

                        Notification::make()
                            ->title(trans('reverse-proxy::strings.notifications.created'))
                            ->success()
                            ->send();
                    }),
            ])
            ->emptyStateIcon('tabler-route')
            ->emptyStateHeading(trans('reverse-proxy::strings.no_proxies'))
            ->emptyStateDescription(fn () => static::getBadgeLimit() === 0 ? trans('reverse-proxy::strings.limit_zero') : '');
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('domain')
                    ->label(trans('reverse-proxy::strings.domain'))
                    ->helperText(trans('reverse-proxy::strings.domain_help'))
                    ->required()
                    ->unique(ignoreRecord: true)
                    ->maxLength(253)
                    ->columnSpanFull()
                    ->rule('regex:/^(?=.{1,253}$)(?!-)[a-z0-9-]{1,63}(?<!-)(\.(?!-)[a-z0-9-]{1,63}(?<!-))+$/i'),
                Select::make('allocation_id')
                    ->label(trans('reverse-proxy::strings.allocation'))
                    ->required()
                    ->selectablePlaceholder(false)
                    ->default(fn () => Filament::getTenant()->allocation_id)
                    ->options(function () {
                        /** @var Server $server */
                        $server = Filament::getTenant();

                        return $server->allocations
                            ->mapWithKeys(fn ($allocation) => [
                                $allocation->id => ($allocation->alias ?: $allocation->ip) . ':' . $allocation->port,
                            ])
                            ->all();
                    }),
                Select::make('ssl_mode')
                    ->label(trans('reverse-proxy::strings.ssl_mode'))
                    ->required()
                    ->live()
                    ->selectablePlaceholder(false)
                    ->default(fn () => config('reverse-proxy.letsencrypt.enabled') ? SslMode::LetsEncrypt->value : SslMode::None->value)
                    ->options(function () {
                        $options = [
                            SslMode::None->value => SslMode::None->getLabel(),
                        ];

                        if (config('reverse-proxy.letsencrypt.enabled')) {
                            $options[SslMode::LetsEncrypt->value] = SslMode::LetsEncrypt->getLabel();
                        }

                        $options[SslMode::Manual->value] = SslMode::Manual->getLabel();

                        return $options;
                    }),
                Textarea::make('ssl_certificate')
                    ->label(trans('reverse-proxy::strings.ssl_certificate'))
                    ->helperText(trans('reverse-proxy::strings.ssl_certificate_help'))
                    ->rows(6)
                    ->columnSpanFull()
                    ->dehydrated()
                    ->visible(fn (Get $get) => $get('ssl_mode') === SslMode::Manual->value)
                    ->required(fn (Get $get) => $get('ssl_mode') === SslMode::Manual->value),
                Textarea::make('ssl_key')
                    ->label(trans('reverse-proxy::strings.ssl_key'))
                    ->helperText(trans('reverse-proxy::strings.ssl_key_help'))
                    ->rows(6)
                    ->columnSpanFull()
                    ->dehydrated()
                    ->visible(fn (Get $get) => $get('ssl_mode') === SslMode::Manual->value)
                    ->required(fn (Get $get) => $get('ssl_mode') === SslMode::Manual->value),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListServerProxies::route('/'),
        ];
    }

    protected static function fail(Throwable $exception): never
    {
        Notification::make()
            ->title(trans('reverse-proxy::strings.notifications.failed'))
            ->body(ProxyError::userMessage($exception))
            ->danger()
            ->persistent()
            ->send();

        throw new Halt();
    }
}
