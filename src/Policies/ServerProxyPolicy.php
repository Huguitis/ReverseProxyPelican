<?php

namespace ReverseProxy\Policies;

use App\Models\Server;
use App\Models\User;
use Filament\Facades\Filament;
use ReverseProxy\Enums\ProxyPermission;
use ReverseProxy\Models\ServerProxy;

class ServerProxyPolicy
{
    public function before(User $user, string $ability, string|ServerProxy $proxy): ?bool
    {
        if (is_string($proxy) || Filament::getTenant()) {
            return null;
        }

        return $user->canTarget($proxy->server->node) ? null : false;
    }

    public function viewAny(User $user): bool
    {
        return $this->check($user, ProxyPermission::Read, 'viewList');
    }

    public function view(User $user, ServerProxy $proxy): bool
    {
        return $this->check($user, ProxyPermission::Read, 'view', $proxy);
    }

    public function create(User $user): bool
    {
        return $this->check($user, ProxyPermission::Create, 'create');
    }

    public function update(User $user, ServerProxy $proxy): bool
    {
        return $this->check($user, ProxyPermission::Update, 'update', $proxy);
    }

    public function delete(User $user, ServerProxy $proxy): bool
    {
        return $this->check($user, ProxyPermission::Delete, 'delete', $proxy);
    }

    private function check(User $user, ProxyPermission $permission, string $adminPrefix, ?ServerProxy $proxy = null): bool
    {
        $server = Filament::getTenant();

        if ($server instanceof Server) {
            if ($proxy !== null && $proxy->server_id !== (int) $server->id) {
                return false;
            }

            return $user->can($permission->value, $server);
        }

        return $user->can($adminPrefix . ' ' . ProxyPermission::ADMIN_MODEL);
    }
}
