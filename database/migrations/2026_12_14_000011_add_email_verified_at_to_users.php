<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $schema = Schema::connection('platform');

        if (!$schema->hasColumn('users', 'email_verified_at')) {
            $schema->table('users', function (Blueprint $table) {
                $table->timestamp('email_verified_at')->nullable()->after('password');
            });
        }

        // Akun yang sudah ada sebelum fitur verifikasi dianggap terverifikasi agar tidak terkunci.
        DB::connection('platform')->table('users')
            ->whereNull('email_verified_at')
            ->update(['email_verified_at' => DB::raw('created_at')]);
    }

    public function down(): void
    {
        Schema::connection('platform')->table('users', function (Blueprint $table) {
            $table->dropColumn('email_verified_at');
        });
    }
};
