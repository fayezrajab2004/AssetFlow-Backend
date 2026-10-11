<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->foreignId('organization_id')
                ->index()
                ->constrained()
                ->restrictOnDelete();

            $table->string('role', 50);
            $table->string('status', 20)->default('active');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropForeign(['organization_id']);
        });

        Schema::table('users', function (Blueprint $table) {
            $table->dropIndex(['organization_id']);
        });

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['organization_id', 'role', 'status']);
        });
    }
};
