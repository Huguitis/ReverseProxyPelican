<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use ReverseProxy\Models\ServerProxy;
use ReverseProxy\Services\ProxyManager;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('server_proxies', 'status')) {
            Schema::table('server_proxies', function (Blueprint $table) {
                $table->string('status')->default('pending')->after('ssl_mode');
                $table->text('status_message')->nullable()->after('status');
                $table->timestamp('certificate_expires_at')->nullable()->after('status_message');
            });

            DB::table('server_proxies')->update(['status' => 'active']);
        }

        Schema::table('server_proxies', function (Blueprint $table) {
            $table->dropForeign(['allocation_id']);
        });

        Schema::table('server_proxies', function (Blueprint $table) {
            $table->unsignedInteger('allocation_id')->nullable()->change();
            $table->foreign('allocation_id')->references('id')->on('allocations')->nullOnDelete();
        });
    }

    public function down(): void
    {
        ServerProxy::query()->whereNull('allocation_id')->lazyById()->each(function (ServerProxy $proxy) {
            try {
                app(ProxyManager::class)->delete($proxy, force: true);
            } catch (Throwable $exception) {
                report($exception);
            }
        });

        Schema::table('server_proxies', function (Blueprint $table) {
            $table->dropForeign(['allocation_id']);
        });

        Schema::table('server_proxies', function (Blueprint $table) {
            $table->unsignedInteger('allocation_id')->nullable(false)->change();
            $table->foreign('allocation_id')->references('id')->on('allocations')->cascadeOnDelete();
            $table->dropColumn(['status', 'status_message', 'certificate_expires_at']);
        });
    }
};
