<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('gateway_device_bindings', function (Blueprint $table): void {
            $table->uuid('device_location_id')->nullable();
            $table->boolean('location_cross_sync')->default(false);
            $table->index(['organisation_id', 'device_location_id']);
        });
    }

    public function down(): void
    {
        Schema::table('gateway_device_bindings', function (Blueprint $table): void {
            $table->dropIndex(['organisation_id', 'device_location_id']);
            $table->dropColumn(['device_location_id', 'location_cross_sync']);
        });
    }
};
