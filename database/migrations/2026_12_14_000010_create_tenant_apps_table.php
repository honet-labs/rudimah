<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        $schema = Schema::connection('platform');

        if (!$schema->hasTable('tenant_apps')) {
            $schema->create('tenant_apps', function (Blueprint $table) {
                $table->uuid('id')->primary();
                $table->uuid('tenant_id')->index();
                $table->string('app_slug', 50);
                $table->boolean('is_enabled')->default(true);
                $table->timestamps();
                $table->unique(['tenant_id', 'app_slug']);
            });
        }

        // Backfill: modul PEKAN aktif untuk seluruh ruang kerja yang sudah ada.
        DB::connection('platform')->table('tenants')->pluck('id')->each(function ($tenantId) {
            DB::connection('platform')->table('tenant_apps')->insertOrIgnore([
                'id' => (string) Str::uuid(),
                'tenant_id' => $tenantId,
                'app_slug' => 'pekan',
                'is_enabled' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });
    }

    public function down(): void
    {
        Schema::connection('platform')->dropIfExists('tenant_apps');
    }
};
