<?php

namespace Tests\Feature;

use App\Core\Identity\Models\User;
use App\Core\MFA\MfaManager;
use App\Core\MFA\Models\MfaMethod;
use App\Core\Tenancy\Models\Tenant;
use App\Core\Tenancy\Models\TenantMembership;
use Illuminate\Support\Str;
use Tests\TestCase;

class MfaEnrollmentTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['rudimah.mfa.privileged_roles' => ['owner', 'admin']]);
    }

    private function owner(): User
    {
        $tenant = Tenant::create([
            'id' => (string) Str::uuid(),
            'code' => 'tenant-mfa',
            'name' => 'Tenant MFA',
            'slug' => 'tenant-mfa',
            'status' => 'active',
            'timezone' => 'Asia/Jakarta',
        ]);

        $user = User::create([
            'id' => (string) Str::uuid(),
            'email' => 'owner-' . Str::uuid() . '@test.local',
            'full_name' => 'Pemilik MFA',
            'password' => 'rahasia-uji',
            'is_active' => true,
        ]);

        TenantMembership::create([
            'id' => (string) Str::uuid(),
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'role' => 'owner',
            'status' => 'active',
            'joined_at' => now(),
        ]);

        return $user;
    }

    private function currentCode(string $secret): string
    {
        $manager = app(MfaManager::class);
        $binaryKey = $manager->base32Decode($secret);

        return $manager->calculateTotp($binaryKey, (int) floor(time() / 30));
    }

    public function test_secret_roundtrip_is_valid_base32(): void
    {
        $manager = app(MfaManager::class);
        $secret = $manager->generateSecret();

        $this->assertSame(32, strlen($secret));
        $this->assertMatchesRegularExpression('/^[A-Z2-7]+$/', $secret);
        $this->assertNotFalse($manager->base32Decode($secret));
        $this->assertSame(20, strlen($manager->base32Decode($secret)));
    }

    public function test_totp_code_is_accepted_and_stale_code_rejected(): void
    {
        $manager = app(MfaManager::class);
        $secret = $manager->generateSecret();
        $binaryKey = $manager->base32Decode($secret);

        $current = $manager->calculateTotp($binaryKey, (int) floor(time() / 30));
        $this->assertTrue($manager->verifyTotpCode($secret, $current));

        $stale = $manager->calculateTotp($binaryKey, (int) floor(time() / 30) - 5);
        $this->assertFalse($manager->verifyTotpCode($secret, $stale));
        $this->assertFalse($manager->verifyTotpCode($secret, 'abc'));
    }

    public function test_provisioning_qr_svg_is_rendered_server_side(): void
    {
        $manager = app(MfaManager::class);
        $secret = $manager->generateSecret();

        $svg = $manager->provisioningQrSvg($secret, 'owner@example.test');

        $this->assertStringContainsString('<svg', $svg);
        $this->assertStringContainsString('</svg>', $svg);
    }

    public function test_privileged_user_without_mfa_is_redirected_to_enrollment(): void
    {
        $user = $this->owner();

        $this->actingAs($user)
            ->get('/workspaces')
            ->assertRedirect('/mfa/setup');

        $this->actingAs($user)
            ->get('/mfa/setup')
            ->assertOk();
    }

    public function test_enrollment_activates_totp_and_unlocks_workspace(): void
    {
        $user = $this->owner();

        $this->actingAs($user)->get('/mfa/setup')->assertOk();

        $secret = session('mfa_setup_secret');
        $this->assertNotEmpty($secret);

        $this->actingAs($user)
            ->post('/mfa/setup', ['code' => $this->currentCode($secret)])
            ->assertRedirect('/profile')
            ->assertSessionHas('mfa_verified', true);

        $method = MfaMethod::where('user_id', $user->id)->firstOrFail();
        $this->assertSame('totp', $method->method_type);
        $this->assertTrue((bool) $method->is_verified);

        $this->actingAs($user)
            ->withSession(['mfa_verified' => true])
            ->get('/workspaces')
            ->assertOk();
    }

    public function test_invalid_code_does_not_activate_mfa(): void
    {
        $user = $this->owner();

        $this->actingAs($user)->get('/mfa/setup')->assertOk();

        $this->actingAs($user)
            ->post('/mfa/setup', ['code' => '000000'])
            ->assertSessionHas('error');

        $this->assertSame(0, MfaMethod::where('user_id', $user->id)->count());
    }
}
