<?php

namespace ReverseProxy\Filament\Components;

use App\Enums\TablerIcon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use ReverseProxy\Enums\ProxyStatus;
use ReverseProxy\Models\ServerProxy;

class ProxyTable
{
    public static function configure(Table $table, int $serverId): Table
    {
        return $table
            ->columns(static::columns())
            ->poll(fn () => ServerProxy::query()
                ->where('server_id', $serverId)
                ->where('status', ProxyStatus::Pending->value)
                ->exists() ? '5s' : null)
            ->emptyStateIcon(TablerIcon::Route)
            ->emptyStateHeading(trans('reverse-proxy::strings.no_proxies'));
    }

    /** @return TextColumn[] */
    private static function columns(): array
    {
        return [
            TextColumn::make('domain')
                ->label(trans('reverse-proxy::strings.domain'))
                ->searchable()
                ->copyable()
                ->url(fn (ServerProxy $proxy) => $proxy->status === ProxyStatus::Active ? $proxy->url() : null, shouldOpenInNewTab: true),
            TextColumn::make('target')
                ->label(trans('reverse-proxy::strings.target'))
                ->state(fn (ServerProxy $proxy) => $proxy->target() ?? trans('reverse-proxy::strings.allocation_missing'))
                ->color(fn (ServerProxy $proxy) => $proxy->hasOwnedAllocation() ? null : 'danger'),
            TextColumn::make('ssl_mode')
                ->label(trans('reverse-proxy::strings.ssl_mode'))
                ->badge(),
            TextColumn::make('status')
                ->label(trans('reverse-proxy::strings.status'))
                ->badge()
                ->tooltip(fn (ServerProxy $proxy) => $proxy->status_message),
            TextColumn::make('certificate_expires_at')
                ->label(trans('reverse-proxy::strings.certificate_expires'))
                ->since()
                ->dateTimeTooltip()
                ->placeholder('-')
                ->color(fn (ServerProxy $proxy) => static::expiryColor($proxy)),
            TextColumn::make('created_at')
                ->label(trans('reverse-proxy::strings.created_at'))
                ->since()
                ->dateTimeTooltip()
                ->sortable()
                ->toggleable(isToggledHiddenByDefault: true),
        ];
    }

    private static function expiryColor(ServerProxy $proxy): ?string
    {
        $expiresAt = $proxy->certificate_expires_at;

        if ($expiresAt === null) {
            return null;
        }

        if ($expiresAt->isBefore(now()->addDays(7))) {
            return 'danger';
        }

        return $expiresAt->isBefore(now()->addDays((int) config('reverse-proxy.certificates.expiry_warning_days', 14))) ? 'warning' : 'success';
    }
}
