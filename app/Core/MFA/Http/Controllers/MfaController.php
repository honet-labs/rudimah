<?php

namespace App\Core\MFA\Http\Controllers;

use App\Core\Audit\AuditLogger;
use App\Core\Identity\Models\User;
use App\Core\MFA\MfaManager;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

class MfaController
{
    public function __construct(
        protected MfaManager $mfaManager
    ) {}

    public function showChallenge(Request $request): Response|RedirectResponse
    {
        $user = $request->user();
        if (!$user) {
            return redirect()->route('login');
        }

        // Jika user sudah terverifikasi MFA atau tidak memiliki MFA aktif, arahkan langsung ke workspaces
        if ($request->session()->get('mfa_verified', false) || !$this->hasVerifiedMethod($user)) {
            return redirect()->intended('/workspaces');
        }

        return Inertia::render('Auth/MfaChallenge', [
            'challengeType' => session('mfa_challenge_type', 'totp'),
            'error' => session('error'),
        ]);
    }

    public function verify(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'code' => 'required|string|max:20',
        ]);

        $user = $request->user();
        if (!$user) {
            return redirect()->route('login');
        }

        $code = trim($validated['code']);
        $isTotp = strlen($code) === 6 && ctype_digit($code);
        $isValid = $isTotp
            ? $this->mfaManager->verifyUserCode($user, $code)
            : $this->mfaManager->useRecoveryCode($user, $code);

        if (!$isValid) {
            return back()->with('error', 'Kode autentikasi tidak valid atau telah kedaluwarsa.');
        }

        $request->session()->put('mfa_verified', true);
        $request->session()->forget('mfa_required');

        $remaining = $user->mfaRecoveryCodes()->whereNull('used_at')->count();
        $status = $isTotp
            ? null
            : "Kode pemulihan berhasil dipakai. Sisa kode pemulihan: {$remaining}.";

        $redirect = redirect()->intended('/workspaces');

        return $status ? $redirect->with('status', $status) : $redirect;
    }

    /**
     * Halaman pendaftaran TOTP. Secret disimpan di sesi sampai kode dikonfirmasi.
     * Pendaftaran hanya boleh dilakukan setelah email terverifikasi; penggantian
     * metode yang sudah aktif wajib melewati tantangan MFA (anti bypass).
     */
    public function showSetup(Request $request): Response|RedirectResponse
    {
        $user = $request->user();
        if (!$user) {
            return redirect()->route('login');
        }

        if ($gate = $this->enrollmentGate($request, $user)) {
            return $gate;
        }

        $secret = (string) $request->session()->get('mfa_setup_secret', '');
        if ($secret === '') {
            $secret = $this->mfaManager->generateSecret();
            $request->session()->put('mfa_setup_secret', $secret);
        }

        return Inertia::render('Auth/MfaSetup', [
            'secret' => $secret,
            'otpauthUri' => $this->mfaManager->provisioningUri($secret, $user->email),
            'qrSvg' => $this->mfaManager->provisioningQrSvg($secret, $user->email),
            'methods' => $user->mfaMethods()->get(['id', 'method_type', 'is_verified', 'last_used_at'])
                ->map(fn ($method) => [
                    'id' => $method->id,
                    'method_type' => $method->method_type,
                    'is_verified' => (bool) $method->is_verified,
                    'last_used_at' => $method->last_used_at?->toIso8601String(),
                ]),
            'recoveryCodes' => (array) $request->session()->get('recovery_codes', []),
            'recoveryCodesRemaining' => $user->mfaRecoveryCodes()->whereNull('used_at')->count(),
            'status' => session('status'),
            'error' => session('error'),
        ]);
    }

    public function confirmSetup(Request $request): RedirectResponse
    {
        $user = $request->user();
        if (!$user) {
            return redirect()->route('login');
        }

        if ($gate = $this->enrollmentGate($request, $user)) {
            return $gate;
        }

        $validated = $request->validate([
            'code' => 'required|string|size:6',
        ]);

        $secret = (string) $request->session()->get('mfa_setup_secret', '');
        if ($secret === '') {
            return back()->with('error', 'Sesi pendaftaran MFA kedaluwarsa. Muat ulang halaman.');
        }

        if (!$this->mfaManager->verifyTotpCode($secret, trim($validated['code']))) {
            return back()->with('error', 'Kode TOTP tidak valid. Pastikan jam perangkat akurat.');
        }

        $user->mfaMethods()->where('method_type', 'totp')->delete();
        $method = $user->mfaMethods()->create([
            'id' => (string) Str::uuid(),
            'method_type' => 'totp',
            'credential_identifier' => $user->email,
            'secret_encrypted' => Crypt::encryptString($secret),
            'is_verified' => true,
        ]);

        $recoveryCodes = $this->mfaManager->generateRecoveryCodes($user);

        $request->session()->forget('mfa_setup_secret');
        $request->session()->put('mfa_verified', true);
        $request->session()->forget('mfa_required');
        $request->session()->put('recovery_codes', $recoveryCodes);

        AuditLogger::log('mfa_method_activated', 'mfa_methods', $method->id, null, [
            'method_type' => 'totp',
            'recovery_codes_issued' => count($recoveryCodes),
        ]);

        return redirect()->route('profile.show')
            ->with('status', 'Autentikasi dua faktor (TOTP) berhasil diaktifkan. Simpan kode pemulihan di tempat aman.');
    }

    /**
     * Hapus metode MFA. Wajib konfirmasi kode TOTP atau kode pemulihan (step-up)
     * agar sesi yang dibajak tidak bisa mematikan MFA tanpa faktor kedua.
     */
    public function destroyMethod(Request $request, string $id): RedirectResponse
    {
        $user = $request->user();
        if (!$user) {
            return redirect()->route('login');
        }

        if (!$request->session()->get('mfa_verified', false)) {
            return redirect()->route('mfa.challenge');
        }

        $validated = $request->validate([
            'code' => 'required|string|max:20',
        ]);

        $code = trim($validated['code']);
        $isTotp = strlen($code) === 6 && ctype_digit($code);
        $confirmed = $isTotp
            ? $this->mfaManager->verifyUserCode($user, $code)
            : $this->mfaManager->useRecoveryCode($user, $code);

        if (!$confirmed) {
            return back()->with('error', 'Kode konfirmasi tidak valid. Metode MFA tidak dihapus.');
        }

        $method = $user->mfaMethods()->where('id', $id)->first();
        if (!$method) {
            return back()->with('error', 'Metode MFA tidak ditemukan.');
        }

        $method->delete();

        $remainingMethods = $user->mfaMethods()->where('is_verified', true)->count();
        if ($remainingMethods === 0) {
            $user->mfaRecoveryCodes()->delete();
            $request->session()->forget('mfa_verified');
        }

        AuditLogger::log('mfa_method_removed', 'mfa_methods', $id, [
            'method_type' => $method->method_type,
        ], null);

        $message = $remainingMethods === 0
            ? 'MFA dinonaktifkan. Kode pemulihan lama tidak berlaku lagi.'
            : 'Metode MFA dihapus.';

        return redirect()->route('mfa.setup')->with('status', $message);
    }

    /**
     * Buat ulang kode pemulihan (kode lama hangus). Wajib kode TOTP yang valid.
     */
    public function regenerateRecoveryCodes(Request $request): RedirectResponse
    {
        $user = $request->user();
        if (!$user) {
            return redirect()->route('login');
        }

        if (!$request->session()->get('mfa_verified', false)) {
            return redirect()->route('mfa.challenge');
        }

        $validated = $request->validate([
            'code' => 'required|string|size:6',
        ]);

        if (!$this->mfaManager->verifyUserCode($user, trim($validated['code']))) {
            return back()->with('error', 'Kode TOTP tidak valid. Kode pemulihan tidak diubah.');
        }

        $codes = $this->mfaManager->generateRecoveryCodes($user);
        $request->session()->put('recovery_codes', $codes);

        AuditLogger::log('mfa_recovery_codes_regenerated', 'users', $user->id, null, [
            'recovery_codes_issued' => count($codes),
        ]);

        return redirect()->route('profile.show')
            ->with('status', 'Kode pemulihan baru dibuat. Simpan sekarang, kode lama tidak berlaku lagi.');
    }

    private function hasVerifiedMethod(User $user): bool
    {
        return $user->mfaMethods()->where('is_verified', true)->exists();
    }

    /**
     * Gerbang pendaftaran ulang: email wajib terverifikasi dan penggantian metode
     * yang sudah aktif wajib melewati tantangan MFA terlebih dahulu.
     */
    private function enrollmentGate(Request $request, User $user): ?RedirectResponse
    {
        if (!$user->hasVerifiedEmail()) {
            return redirect()->route('verification.notice');
        }

        if ($this->hasVerifiedMethod($user) && !$request->session()->get('mfa_verified', false)) {
            return redirect()->route('mfa.challenge');
        }

        return null;
    }
}
