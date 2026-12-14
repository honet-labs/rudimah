<?php

namespace Tests\Feature;

use App\Core\Identity\Models\User;
use App\Core\Tenancy\Models\Tenant;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Tests\TestCase;

class EmailVerificationTest extends TestCase
{
    private function unverifiedUser(): User
    {
        $user = User::create([
            'id' => (string) Str::uuid(),
            'email' => Str::uuid() . '@test.local',
            'full_name' => 'Pengguna Belum Verifikasi',
            'password' => 'rahasia-uji',
            'is_active' => true,
        ]);

        $user->forceFill(['email_verified_at' => null])->save();

        return $user;
    }

    private function verifiedUser(): User
    {
        $tenant = Tenant::create([
            'id' => (string) Str::uuid(),
            'code' => 'tenant-verify',
            'name' => 'Tenant Verifikasi',
            'slug' => 'tenant-verify',
            'status' => 'active',
            'timezone' => 'Asia/Jakarta',
        ]);

        $user = User::create([
            'id' => (string) Str::uuid(),
            'email' => Str::uuid() . '@test.local',
            'full_name' => 'Pengguna Terverifikasi',
            'password' => 'rahasia-uji',
            'is_active' => true,
        ]);

        \App\Core\Tenancy\Models\TenantMembership::create([
            'id' => (string) Str::uuid(),
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'role' => 'viewer',
            'status' => 'active',
            'joined_at' => now(),
        ]);

        return $user;
    }

    public function test_unverified_user_is_redirected_to_verification_notice(): void
    {
        $user = $this->unverifiedUser();

        $this->actingAs($user)
            ->get('/workspaces')
            ->assertRedirect('/email/verify');

        $this->actingAs($user)
            ->get('/email/verify')
            ->assertOk();
    }

    public function test_signed_link_verifies_email(): void
    {
        $user = $this->unverifiedUser();

        $url = URL::temporarySignedRoute('verification.verify', now()->addMinutes(60), [
            'id' => $user->id,
            'hash' => sha1($user->getEmailForVerification()),
        ]);

        $this->actingAs($user)->get($url)->assertRedirect('/workspaces');

        $this->assertTrue($user->fresh()->hasVerifiedEmail());
    }

    public function test_invalid_hash_is_rejected(): void
    {
        $user = $this->unverifiedUser();

        $url = URL::temporarySignedRoute('verification.verify', now()->addMinutes(60), [
            'id' => $user->id,
            'hash' => sha1('email-lain@test.local'),
        ]);

        $this->actingAs($user)->get($url)->assertForbidden();
        $this->assertFalse($user->fresh()->hasVerifiedEmail());
    }

    public function test_verified_user_can_reach_workspace(): void
    {
        $user = $this->verifiedUser();

        $this->actingAs($user)
            ->get('/workspaces')
            ->assertOk();
    }

    public function test_resend_sends_link_when_mail_channel_is_configured(): void
    {
        config([
            'rudimah.notifications.mail.host' => 'smtp.test.local',
            'mail.default' => 'array',
        ]);

        $user = $this->unverifiedUser();

        $this->actingAs($user)
            ->post('/email/verification-notification')
            ->assertSessionHas('status', 'Tautan verifikasi telah dikirim ke email Anda.');
    }

    public function test_resend_is_rejected_when_no_channel_is_configured(): void
    {
        config([
            'rudimah.notifications.mail.host' => '',
            'rudimah.notifications.telegram.bot_token' => '',
            'rudimah.notifications.whatsapp.waha_api_url' => '',
        ]);

        $user = $this->unverifiedUser();

        $this->actingAs($user)
            ->post('/email/verification-notification')
            ->assertSessionHas('error');
    }
}
