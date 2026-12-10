<?php

namespace ReverseProxy\Filament\Admin\Resources\Servers\RelationManagers;

use App\Enums\TablerIcon;
use App\Models\Server;
use BackedEnum;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use ReverseProxy\Filament\Components\ProxyActions;
use ReverseProxy\Filament\Components\ProxyForm;
use ReverseProxy\Filament\Components\ProxyTable;

/**
 * @method Server getOwnerRecord()
 */
class ServerProxyRelationManager extends RelationManager
{
    protected static string $relationship = 'serverProxies';

    protected static string|BackedEnum|null $icon = TablerIcon::Route;

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return trans_choice('reverse-proxy::strings.proxy', 2);
    }

    public function form(Schema $schema): Schema
    {
        return $schema->components(ProxyForm::components($this->getOwnerRecord()));
    }

    public function table(Table $table): Table
    {
        return ProxyTable::configure($table, $this->getOwnerRecord()->id)
            ->heading(fn () => trans_choice('reverse-proxy::strings.proxy', 2) . ' (' . trans('reverse-proxy::strings.limit') . ': ' . ($this->getOwnerRecord()->proxy_limit ?? 0) . ')')
            ->recordActions([
                ProxyActions::edit(verbose: true),
                ProxyActions::resync(verbose: true),
                ProxyActions::delete(verbose: true),
            ])
            ->headerActions([
                ProxyActions::create(fn () => $this->getOwnerRecord(), enforceLimit: false, verbose: true),
            ]);
    }
}
