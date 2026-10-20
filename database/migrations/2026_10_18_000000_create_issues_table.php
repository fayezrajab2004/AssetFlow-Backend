<?php

use App\Enums\IssueStatus;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('issues', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_id')
                ->constrained()
                ->restrictOnDelete();
            $table->foreignId('asset_id')
                ->constrained()
                ->restrictOnDelete();
            $table->foreignId('reported_by')
                ->constrained('users')
                ->restrictOnDelete();
            $table->text('description');
            $table->string('status', 30)
                ->default(IssueStatus::Reported->value);
            $table->timestamps();

            $table->index(['organization_id', 'id']);
            $table->index(['organization_id', 'reported_by', 'id']);
            $table->index('asset_id');
            $table->index('reported_by');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('issues');
    }
};
