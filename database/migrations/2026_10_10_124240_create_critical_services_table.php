<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('critical_services', function (Blueprint $table) {
            $table->id();

            $table->foreignId('organization_id')
                ->index()
                ->constrained()
                ->restrictOnDelete();

            $table->string('name');
            $table->string('criticality', 20);
            $table->text('description')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('critical_services');
    }
};
