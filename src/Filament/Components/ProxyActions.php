<?php

namespace ReverseProxy\Filament\Components;

use App\Enums\TablerIcon;
use App\Models\Server;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Notifications\Notification;
use Filament\Support\Exceptions\Halt;
use Livewire\Component;
use ReverseProxy\Models\ServerProxy;
use ReverseProxy\Services\ProxyManager;
use ReverseProxy\Support\ProxyError;
use Throwable;

class ProxyActions
{
    /** @param  Closure(): Server  $server */
    public static function create(Closure $server, bool $enforceLimit, bool $verbose = false): CreateAction
    {
        return CreateAction::make()
            ->label(trans('reverse-proxy::strings.create_proxy'))
            ->icon(TablerIcon::Route)
            ->createAnother(false)
            ->successNotificationTitle(trans('reverse-proxy::strings.notifications.queued'))
            ->using(function (array $data, ProxyManager $manager, Component $livewire) use ($server, $enforceLimit, $verbose) {
                try {
                    $proxy = $manager->create($server(), $data, $enforceLimit);
                } catch (Throwable $exception) {
                    static::fail($exception, $verbose);
                }

                $livewire->dispatch('refresh-sidebar');

                return $proxy;
            });
    }

    public static function edit(bool $verbose = false): EditAction
    {
        return EditAction::make()
            ->successNotificationTitle(trans('reverse-proxy::strings.notifications.queued'))
            ->using(function (ServerProxy $record, array $data, ProxyManager $manager) use ($verbose) {
                try {
                    return $manager->update($record, $data);
                } catch (Throwable $exception) {
                    static::fail($exception, $verbose);
                }
            });
    }

    public static function resync(bool $verbose = false): Action
    {
        return Action::make('resync')
            ->label(trans('reverse-proxy::strings.resync'))
            ->icon(TablerIcon::Refresh)
            ->color('gray')
            ->requiresConfirmation()
            ->modalDescription(trans('reverse-proxy::strings.resync_confirm'))
            ->authorize(fn (ServerProxy $record): bool => (bool) user()?->can('update', $record))
            ->action(function (ServerProxy $record, ProxyManager $manager) use ($verbose) {
                try {
                    $manager->resync($record);
                } catch (Throwable $exception) {
                    static::fail($exception, $verbose);
                }

                Notification::make()
                    ->title(trans('reverse-proxy::strings.notifications.resync_queued'))
                    ->success()
                    ->send();
            });
    }

    public static function delete(bool $verbose = false): DeleteAction
    {
        return DeleteAction::make()
            ->successNotificationTitle(trans('reverse-proxy::strings.notifications.deleted'))
            ->using(function (ServerProxy $record, ProxyManager $manager, Component $livewire) use ($verbose) {
                try {
                    $manager->delete($record);
                } catch (Throwable $exception) {
                    static::fail($exception, $verbose);
                }

                $livewire->dispatch('refresh-sidebar');

                return true;
            });
    }

    private static function fail(Throwable $exception, bool $verbose): never
    {
        Notification::make()
            ->title(trans('reverse-proxy::strings.notifications.failed'))
            ->body(ProxyError::userMessage($exception, $verbose))
            ->danger()
            ->persistent()
            ->send();

        throw new Halt();
    }
}
