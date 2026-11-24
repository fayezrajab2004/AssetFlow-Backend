<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('issues', function (Blueprint $table): void {
            $table->index(
                ['organization_id', 'asset_id', 'created_at', 'id'],
                'issues_org_asset_created_id_idx',
            );
        });
    }

    public function down(): void
    {
        Schema::table('issues', function (Blueprint $table): void {
            $table->dropIndex('issues_org_asset_created_id_idx');
        });
    }
};
