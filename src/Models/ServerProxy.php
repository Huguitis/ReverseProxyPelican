<?php

namespace ReverseProxy\Models;

use App\Models\Allocation;
use App\Models\Server;
use Filament\Support\Contracts\HasLabel;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use ReverseProxy\Enums\ProxyStatus;
use ReverseProxy\Enums\SslMode;

/**
 * @property int $id
 * @property string $domain
 * @property SslMode $ssl_mode
 * @property ProxyStatus $status
 * @property string|null $status_message
 * @property Carbon|null $certificate_expires_at
 * @property int $server_id
 * @property int|null $allocation_id
 * @property Server $server
 * @property Allocation|null $allocation
 */
class ServerProxy extends Model implements HasLabel
{
    protected $table = 'server_proxies';

    protected $fillable = [
        'domain',
        'ssl_mode',
        'allocation_id',
    ];

    protected $attributes = [
        'status' => 'pending',
    ];

    protected $with = ['allocation'];

    protected function casts(): array
    {
        return [
            'ssl_mode' => SslMode::class,
            'status' => ProxyStatus::class,
            'certificate_expires_at' => 'datetime',
            'server_id' => 'integer',
            'allocation_id' => 'integer',
        ];
    }

    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }

    public function allocation(): BelongsTo
    {
        return $this->belongsTo(Allocation::class);
    }

    public function hasOwnedAllocation(): bool
    {
        return $this->allocation !== null && (int) $this->allocation->server_id === (int) $this->server_id;
    }

    public function targetHost(): ?string
    {
        if (! $this->allocation) {
            return null;
        }

        return $this->allocation->alias ?: $this->allocation->ip;
    }

    public function targetPort(): ?int
    {
        return $this->allocation ? (int) $this->allocation->port : null;
    }

    public function target(): ?string
    {
        return $this->allocation ? $this->targetHost() . ':' . $this->targetPort() : null;
    }

    public function url(): string
    {
        return ($this->ssl_mode->usesSsl() ? 'https' : 'http') . '://' . $this->domain;
    }

    public function getLabel(): string|Htmlable|null
    {
        return $this->domain;
    }
}
