<?php

namespace ReverseProxy\Jobs;

use App\Models\User;
use Filament\Notifications\Notification;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use ReverseProxy\Enums\SslMode;
use ReverseProxy\Models\ServerProxy;
use ReverseProxy\Services\ProxyManager;

class ApplyProxyConfiguration implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout;

    public bool $deleteWhenMissingModels = true;

    public function __construct(
        public ServerProxy $proxy,
        public ?SslMode $previousMode = null,
        public ?int $userId = null,
    ) {
        $this->timeout = max(600, (int) config('reverse-proxy.nginx.command_timeout', 120) * 8);
    }

    public function handle(ProxyManager $manager): void
    {
        $applied = $manager->apply($this->proxy, $this->previousMode);

        $proxy = $this->proxy->fresh();
        $user = $this->userId ? User::query()->find($this->userId) : null;

        if ($proxy === null || $user === null) {
            return;
        }

        Notification::make()
            ->title(trans($applied ? 'reverse-proxy::strings.notifications.applied' : 'reverse-proxy::strings.notifications.apply_failed', ['domain' => $proxy->domain]))
            ->body($applied ? null : $proxy->status_message)
            ->status($applied ? 'success' : 'danger')
            ->sendToDatabase($user);
    }
}
