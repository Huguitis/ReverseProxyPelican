<?php

use ReverseProxy\Models\ServerProxy;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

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
        // Let each model clean up its Nginx vhost / certificates before the
        // table is dropped instead of orphaning files on disk.
        ServerProxy::all()->each(function (ServerProxy $proxy) {
            try {
                $proxy->delete();
            } catch (Throwable) {
            }
        });

        Schema::dropIfExists('server_proxies');
    }
};
