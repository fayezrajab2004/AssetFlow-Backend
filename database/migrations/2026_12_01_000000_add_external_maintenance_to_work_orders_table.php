<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('work_orders', function (Blueprint $table): void {
            $table->string('maintenance_type')->default('internal');
            $table->string('external_provider_name')->nullable();
            $table->string('external_provider_contact')->nullable();
            $table->text('external_reason')->nullable();
            $table->decimal('external_service_cost', 12, 2)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('work_orders', function (Blueprint $table): void {
            $table->dropColumn([
                'maintenance_type',
                'external_provider_name',
                'external_provider_contact',
                'external_reason',
                'external_service_cost',
            ]);
        });
    }
};
