<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('accounts', function (Blueprint $table) {
            $table->id();
            $table->string('external_id')->unique();
            $table->string('username')->index();
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('refresh_interval_seconds')->default(3600);
            $table->timestamp('next_refresh_at')->nullable()->index();
            $table->timestamp('last_refreshed_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('accounts');
    }
};
