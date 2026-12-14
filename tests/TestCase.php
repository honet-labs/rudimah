<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\DB;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'app.key' => 'base64:' . base64_encode(str_repeat('t', 32)),
            'app.env' => 'testing',
            // Penegakan MFA untuk peran privileged diuji khusus di MfaEnrollmentTest.
            'rudimah.mfa.privileged_roles' => ['__none__'],
            'session.driver' => 'array',
            'cache.default' => 'array',
            'database.default' => 'platform',
            'database.connections.platform' => [
                'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true,
            ],
            'database.connections.pekan' => [
                'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true,
            ],
        ]);

        DB::purge('platform');
        DB::purge('pekan');

        foreach (glob(database_path('migrations/*.php')) as $file) {
            (require $file)->up();
        }

        // Sebagian besar pengujian berfokus pada otorisasi/MFA, bukan alur verifikasi email:
        // akun uji dianggap sudah terverifikasi kecuali dinyatakan lain secara eksplisit.
        \App\Core\Identity\Models\User::creating(function ($user) {
            if ($user->email_verified_at === null) {
                $user->email_verified_at = now();
            }
        });
    }
}
