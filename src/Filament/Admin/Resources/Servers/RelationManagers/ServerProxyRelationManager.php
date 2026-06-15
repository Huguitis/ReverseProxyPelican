<?php

namespace ReverseProxy\Filament\Admin\Resources\Servers\RelationManagers;

use App\Models\Server;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use ReverseProxy\Models\ServerProxy;
use ReverseProxy\Services\NginxProxyService;
use ReverseProxy\Support\ProxyError;
use Throwable;

/**
 * @method Server getOwnerRecord()
 */
class ServerProxyRelationManager extends RelationManager
{
    protected static string $relationship = 'serverProxies';

    public function table(Table $table): Table
    {
        return $table
            ->heading(fn () => trans_choice('reverse-proxy::strings.proxy', 2) . ' (' . trans('reverse-proxy::strings.limit') . ': ' . ($this->getOwnerRecord()->proxy_limit ?? 0) . ')')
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
            ])
            ->recordActions([
                Action::make('resync')
                    ->label(trans('reverse-proxy::strings.resync'))
                    ->icon('tabler-refresh')
                    ->requiresConfirmation()
                    ->action(function (ServerProxy $proxy, NginxProxyService $nginx) {
                        try {
                            $nginx->resync($proxy);

                            Notification::make()
                                ->title(trans('reverse-proxy::strings.notifications.resynced'))
                                ->success()
                                ->send();
                        } catch (Throwable $exception) {
                            Notification::make()
                                ->title(trans('reverse-proxy::strings.notifications.failed'))
                                ->body(ProxyError::userMessage($exception))
                                ->danger()
                                ->persistent()
                                ->send();
                        }
                    }),
                DeleteAction::make(),
            ]);
    }
}
