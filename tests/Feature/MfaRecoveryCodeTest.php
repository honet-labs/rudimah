<?php

namespace Tests\Feature;

use App\Core\Identity\Models\User;
use App\Core\MFA\MfaManager;
use App\Core\MFA\Models\MfaMethod;
use App\Core\MFA\Models\MfaRecoveryCode;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use Tests\TestCase;

class MfaRecoveryCodeTest extends TestCase
{
    private const SECRET = 'JBSWY3DPEHPK3PXP';

    private function user(bool $verified = true): User
    {
        $user = User::create([
            'id' => (string) Str::uuid(),
            'email' => 'mfa-' . Str::uuid() . '@test.local',
            'full_name' => 'Pengguna MFA',
            'password' => 'rahasia-uji',
            'is_active' => true,
        ]);

        if (!$verified) {
            $user->forceFill(['email_verified_at' => null])->save();
        }

        return $user;
    }

    private function enableTotp(User $user, string $secret = self::SECRET): MfaMethod
    {
        return MfaMethod::create([
            'id' => (string) Str::uuid(),
            'user_id' => $user->id,
            'method_type' => 'totp',
            'credential_identifier' => $user->email,
            'secret_encrypted' => Crypt::encryptString($secret),
            'is_verified' => true,
        ]);
    }

    private function totp(string $secret = self::SECRET): string
    {
        $manager = app(MfaManager::class);

        return $manager->calculateTotp($manager->base32Decode($secret), (int) floor(time() / 30));
    }

    public function test_setup_requires_verified_email(): void
    {
        $user = $this->user(verified: false);

        $this->actingAs($user)
            ->get('/mfa/setup')
            ->assertRedirect('/email/verify');

        $this->actingAs($user)
            ->post('/mfa/setup', ['code' => '123456'])
            ->assertRedirect('/email/verify');
    }

    public function test_existing_mfa_cannot_be_replaced_without_completing_challenge(): void
    {
        $user = $this->user();
        $method = $this->enableTotp($user);

        $this->actingAs($user)
            ->get('/mfa/setup')
            ->assertRedirect('/mfa/challenge');

        $this->actingAs($user)
            ->withSession(['mfa_setup_secret' => 'NEWSECRETNEWSECRET'])
            ->post('/mfa/setup', ['code' => $this->totp()])
            ->assertRedirect('/mfa/challenge');

        $this->assertSame($method->id, $user->mfaMethods()->first()?->id);
        $this->assertSame(1, $user->mfaMethods()->count());
    }

    public function test_enrollment_issues_recovery_codes_that_work_exactly_once(): void
    {
        $user = $this->user();

        $this->actingAs($user)
            ->withSession(['mfa_setup_secret' => self::SECRET])
            ->post('/mfa/setup', ['code' => $this->totp()])
            ->assertRedirect('/profile')
            ->assertSessionHas('mfa_verified', true);

        $codes = session('recovery_codes');
        $this->assertIsArray($codes);
        $this->assertCount(10, $codes);
        $this->assertSame(10, MfaRecoveryCode::where('user_id', $user->id)->whereNull('used_at')->count());

        $recoveryCode = $codes[0];

        $this->actingAs($user)
            ->withSession(['mfa_verified' => false])
            ->post('/mfa/verify', ['code' => $recoveryCode])
            ->assertRedirect('/workspaces')
            ->assertSessionHas('mfa_verified', true);

        $this->assertSame(9, MfaRecoveryCode::where('user_id', $user->id)->whereNull('used_at')->count());

        // Kode yang sama tidak boleh dipakai dua kali.
        $this->actingAs($user)
            ->withSession(['mfa_verified' => false])
            ->post('/mfa/verify', ['code' => $recoveryCode])
            ->assertSessionHas('error');

        $this->assertFalse((bool) session('mfa_verified'));
    }

    public function test_removing_method_requires_code_confirmation(): void
    {
        $user = $this->user();
        $method = $this->enableTotp($user);

        $this->actingAs($user)
            ->withSession(['mfa_verified' => true])
            ->json('DELETE', "/mfa/methods/{$method->id}")
            ->assertStatus(422)
            ->assertJsonValidationErrors('code');

        $this->assertSame(1, $user->mfaMethods()->count());

        $this->actingAs($user)
            ->withSession(['mfa_verified' => true])
            ->json('DELETE', "/mfa/methods/{$method->id}", ['code' => '000000'])
            ->assertSessionHas('error');

        $this->assertSame(1, $user->mfaMethods()->count());

        $this->actingAs($user)
            ->withSession(['mfa_verified' => true])
            ->json('DELETE', "/mfa/methods/{$method->id}", ['code' => $this->totp()])
            ->assertRedirect('/mfa/setup')
            ->assertSessionMissing('mfa_verified');

        $this->assertSame(0, $user->mfaMethods()->count());
    }

    public function test_recovery_codes_cannot_be_regenerated_without_verified_session(): void
    {
        $user = $this->user();
        $this->enableTotp($user);

        $this->actingAs($user)
            ->post('/mfa/recovery-codes', ['code' => $this->totp()])
            ->assertRedirect('/mfa/challenge');

        $this->actingAs($user)
            ->withSession(['mfa_verified' => true])
            ->post('/mfa/recovery-codes', ['code' => '000000'])
            ->assertSessionHas('error');

        $this->assertSame(0, MfaRecoveryCode::where('user_id', $user->id)->count());
    }

    public function test_recovery_codes_can_be_regenerated_with_valid_totp(): void
    {
        $user = $this->user();
        $this->enableTotp($user);

        $this->actingAs($user)
            ->withSession(['mfa_verified' => true])
            ->post('/mfa/recovery-codes', ['code' => $this->totp()])
            ->assertRedirect('/profile')
            ->assertSessionHas('status');

        $this->assertSame(10, MfaRecoveryCode::where('user_id', $user->id)->whereNull('used_at')->count());
    }
}
