<?php

namespace ReverseProxy\Models;

use App\Models\Allocation;
use App\Models\Server;
use Filament\Support\Contracts\HasLabel;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use ReverseProxy\Enums\SslMode;
use ReverseProxy\Services\NginxProxyService;

class ServerProxy extends Model implements HasLabel
{
    protected $table = 'server_proxies';

    protected $fillable = [
        'domain',
        'ssl_mode',
        'server_id',
        'allocation_id',
    ];

    protected $with = ['allocation'];

    protected function casts(): array
    {
        return [
            'ssl_mode' => SslMode::class,
        ];
    }

    protected static function booted(): void
    {
        static::deleted(function (self $proxy) {
            try {
                app(NginxProxyService::class)->remove($proxy);
            } catch (\Throwable $exception) {
                report($exception);
            }
        });
    }

    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }

    public function allocation(): BelongsTo
    {
        return $this->belongsTo(Allocation::class);
    }

    public function targetHost(): string
    {
        return $this->allocation->alias ?: $this->allocation->ip;
    }

    public function targetPort(): int
    {
        return (int) $this->allocation->port;
    }

    public function target(): string
    {
        return $this->targetHost() . ':' . $this->targetPort();
    }

    public function getLabel(): string|Htmlable|null
    {
        return $this->domain;
    }
}
