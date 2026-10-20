<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('issue_ai_analyses', function (Blueprint $table): void {
            $table->id();

            $table->foreignId('issue_id')
                ->unique()
                ->constrained('issues')
                ->cascadeOnDelete();

            $table->string('category', 50)->nullable();
            $table->string('severity', 20)->nullable();

            $table->json('possible_causes')->nullable();
            $table->json('suggested_checks')->nullable();

            $table->string('status', 20)->default('failed');

            $table->timestamp('analyzed_at')->nullable();
            $table->text('error_message')->nullable();

            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('issue_ai_analyses');
    }
};
