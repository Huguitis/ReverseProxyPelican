<?php

namespace ReverseProxy\Filament\Components;

use App\Models\Allocation;
use App\Models\Server;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Database\Eloquent\Model;
use ReverseProxy\Enums\SslMode;
use ReverseProxy\Models\ServerProxy;
use ReverseProxy\Rules\ValidProxyDomain;
use ReverseProxy\Services\ProxyManager;

class ProxyForm
{
    /** @return Component[] */
    public static function components(Server $server): array
    {
        return [
            TextInput::make('domain')
                ->label(trans('reverse-proxy::strings.domain'))
                ->helperText(trans('reverse-proxy::strings.domain_help'))
                ->placeholder('play.example.com')
                ->required()
                ->maxLength(253)
                ->disabledOn('edit')
                ->rule(new ValidProxyDomain())
                ->columnSpanFull(),
            Select::make('allocation_id')
                ->label(trans('reverse-proxy::strings.allocation'))
                ->required()
                ->selectablePlaceholder(false)
                ->options(fn () => static::allocationOptions($server))
                ->default(fn () => static::defaultAllocation($server)),
            Select::make('ssl_mode')
                ->label(trans('reverse-proxy::strings.ssl_mode'))
                ->required()
                ->live()
                ->selectablePlaceholder(false)
                ->options(fn (?Model $record) => static::sslModeOptions($record))
                ->default(fn () => config('reverse-proxy.letsencrypt.enabled') ? SslMode::LetsEncrypt->value : SslMode::None->value),
            static::pemField('ssl_certificate', 'ssl_certificate'),
            static::pemField('ssl_key', 'ssl_key'),
        ];
    }

    private static function pemField(string $name, string $translation): Textarea
    {
        return Textarea::make($name)
            ->label(trans("reverse-proxy::strings.{$translation}"))
            ->helperText(fn (?Model $record) => static::keepsCertificate($record)
                ? trans('reverse-proxy::strings.ssl_keep_current')
                : trans("reverse-proxy::strings.{$translation}_help"))
            ->rows(6)
            ->columnSpanFull()
            ->visible(fn (Get $get) => SslMode::fromState($get('ssl_mode')) === SslMode::Manual)
            ->required(fn (Get $get, ?Model $record) => SslMode::fromState($get('ssl_mode')) === SslMode::Manual && ! static::keepsCertificate($record));
    }

    /** @return array<int, string> */
    private static function allocationOptions(Server $server): array
    {
        return app(ProxyManager::class)
            ->eligibleAllocations($server)
            ->mapWithKeys(fn (Allocation $allocation) => [
                $allocation->id => ($allocation->alias ?: $allocation->ip) . ':' . $allocation->port,
            ])
            ->all();
    }

    private static function defaultAllocation(Server $server): ?int
    {
        $eligible = app(ProxyManager::class)->eligibleAllocations($server);

        return $eligible->firstWhere('id', $server->allocation_id)?->id ?? $eligible->first()?->id;
    }

    /** @return array<string, string> */
    private static function sslModeOptions(?Model $record): array
    {
        $current = $record instanceof ServerProxy ? $record->ssl_mode : null;

        return collect(SslMode::cases())
            ->filter(fn (SslMode $mode) => $mode !== SslMode::LetsEncrypt
                || config('reverse-proxy.letsencrypt.enabled')
                || $current === SslMode::LetsEncrypt)
            ->mapWithKeys(fn (SslMode $mode) => [$mode->value => $mode->getLabel()])
            ->all();
    }

    private static function keepsCertificate(?Model $record): bool
    {
        return $record instanceof ServerProxy && $record->ssl_mode === SslMode::Manual;
    }
}
