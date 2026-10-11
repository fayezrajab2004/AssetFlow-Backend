<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('asset_service', function (Blueprint $table) {
            $table->foreignId('asset_id')
                ->constrained('assets')
                ->cascadeOnDelete();

            $table->foreignId('service_id')
                ->index()
                ->constrained('critical_services')
                ->cascadeOnDelete();

            $table->primary(['asset_id', 'service_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('asset_service');
    }
};
