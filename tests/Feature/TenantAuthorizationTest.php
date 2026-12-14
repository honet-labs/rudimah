<?php

namespace Tests\Feature;

use App\Core\Identity\Models\User;
use App\Core\Tenancy\Models\Tenant;
use App\Core\Tenancy\Models\TenantMembership;
use App\Core\Tenancy\TenantContext;
use App\Modules\Pekan\Models\FinanceTransaction;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class TenantAuthorizationTest extends TestCase
{
    public function createApplication()
    {
        $app = require dirname(__DIR__, 2) . '/bootstrap/app.php';
        $app->make(Kernel::class)->bootstrap();
        return $app;
    }

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'app.key' => 'base64:' . base64_encode(str_repeat('t', 32)),
            'app.env' => 'testing',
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
    }

    protected function tearDown(): void
    {
        TenantContext::clear();
        parent::tearDown();
    }

    private function tenant(string $slug): Tenant
    {
        return Tenant::create([
            'id' => (string) Str::uuid(),
            'code' => $slug,
            'name' => ucfirst($slug),
            'slug' => $slug,
            'status' => 'active',
            'timezone' => 'Asia/Jakarta',
        ]);
    }

    private function member(Tenant $tenant, string $role): User
    {
        $user = User::create([
            'id' => (string) Str::uuid(),
            'email' => Str::uuid() . '@test.local',
            'full_name' => 'Pengguna Uji',
            'password' => 'rahasia-uji',
            'is_active' => true,
        ]);

        TenantMembership::create([
            'id' => (string) Str::uuid(),
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'role' => $role,
            'status' => 'active',
            'joined_at' => now(),
        ]);

        return $user;
    }

    public function test_user_cannot_read_other_tenant(): void
    {
        $tenantA = $this->tenant('tenant-a');
        $tenantB = $this->tenant('tenant-b');
        $user = $this->member($tenantA, 'owner');

        $this->actingAs($user)
            ->get('/t/tenant-a/apps/pekan/transactions')
            ->assertOk();

        $this->actingAs($user)
            ->get('/t/tenant-b/apps/pekan/transactions')
            ->assertForbidden();
    }

    public function test_viewer_is_read_only(): void
    {
        $tenant = $this->tenant('tenant-viewer');
        $user = $this->member($tenant, 'viewer');

        $this->actingAs($user)
            ->get('/t/tenant-viewer/apps/pekan/transactions')
            ->assertOk();

        $this->actingAs($user)
            ->post('/t/tenant-viewer/apps/pekan/transactions', [
                'type' => 'expense',
                'amount_minor' => 1000,
                'transaction_date' => '2026-12-14',
                'description' => 'Uji viewer',
            ])
            ->assertForbidden();

        $this->assertSame(0, FinanceTransaction::withoutGlobalScopes()->count());
    }

    public function test_owner_can_create_transaction(): void
    {
        $tenant = $this->tenant('tenant-owner');
        $user = $this->member($tenant, 'owner');

        $this->actingAs($user)
            ->post('/t/tenant-owner/apps/pekan/transactions', [
                'type' => 'expense',
                'amount_minor' => 25000,
                'transaction_date' => '2026-12-14',
                'description' => 'Makan siang',
            ])
            ->assertRedirect('/t/tenant-owner/apps/pekan/transactions');

        $this->assertSame(1, FinanceTransaction::withoutGlobalScopes()->count());
    }

    public function test_disabled_app_is_not_reachable(): void
    {
        $tenant = $this->tenant('tenant-apps');
        $user = $this->member($tenant, 'owner');

        $this->actingAs($user)
            ->get('/t/tenant-apps/apps/app1')
            ->assertNotFound();
    }

    public function test_app_disabled_for_tenant_is_not_reachable(): void
    {
        $tenant = $this->tenant('tenant-entitlement');
        $user = $this->member($tenant, 'owner');

        \App\Core\Applications\Models\TenantApp::query()
            ->where('tenant_id', $tenant->id)
            ->where('app_slug', 'pekan')
            ->update(['is_enabled' => false]);

        $this->actingAs($user)
            ->get('/t/tenant-entitlement/apps/pekan/transactions')
            ->assertNotFound();
    }

    public function test_webhook_requires_configured_secret_and_valid_signature(): void
    {
        config(['rudimah.webhooks.telegram_secret' => '']);

        $this->postJson('/api/webhook/telegram', [])->assertStatus(503);

        config(['rudimah.webhooks.telegram_secret' => 'secret-uji']);

        $this->postJson('/api/webhook/telegram', [], ['X-Telegram-Bot-Api-Secret-Token' => 'salah'])
            ->assertForbidden();

        $this->postJson('/api/webhook/telegram', [], ['X-Telegram-Bot-Api-Secret-Token' => 'secret-uji'])
            ->assertOk();
    }
}
