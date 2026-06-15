<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Idempotent: never recreate (and therefore never reset to 0) a column
        // that already exists, e.g. on a reinstall/update.
        if (Schema::hasColumn('servers', 'proxy_limit')) {
            return;
        }

        Schema::table('servers', function (Blueprint $table) {
            $table->unsignedInteger('proxy_limit')->default(0)->after('backup_limit');
        });
    }

    public function down(): void
    {
        // Deliberately NOT dropping the column. proxy_limit is a per-server admin
        // setting; dropping it on uninstall/rollback would wipe every server's
        // configured limit, and a reinstall would silently reset them all to 0.
        // Preserving it costs only a harmless orphan column if the plugin is
        // removed for good.
    }
};
