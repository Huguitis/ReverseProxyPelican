<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use ReverseProxy\Models\ServerProxy;
use ReverseProxy\Services\NginxProxyService;
use ReverseProxy\Services\ProxyManager;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('server_proxies', function (Blueprint $table) {
            $table->increments('id');
            $table->string('domain');
            $table->string('ssl_mode')->default('none');

            $table->unsignedInteger('server_id');
            $table->foreign('server_id')->references('id')->on('servers')->cascadeOnDelete();

            $table->unsignedInteger('allocation_id');
            $table->foreign('allocation_id')->references('id')->on('allocations')->cascadeOnDelete();

            $table->timestamps();

            // A domain can only point at one place at a time.
            $table->unique('domain');
        });
    }

    public function down(): void
    {
        ServerProxy::query()->lazyById()->each(function (ServerProxy $proxy) {
            try {
                app(ProxyManager::class)->delete($proxy, force: true);
            } catch (Throwable $exception) {
                report($exception);
            }
        });

        try {
            app(NginxProxyService::class)->removeSupportFiles();
        } catch (Throwable $exception) {
            report($exception);
        }

        Schema::dropIfExists('server_proxies');
    }
};
