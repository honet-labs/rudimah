<?php

namespace App\Core\MFA\Http\Controllers;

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
        if ($request->session()->get('mfa_verified', false) || !$user->mfaMethods()->where('is_verified', true)->exists()) {
            return redirect()->intended('/workspaces');
        }

        return Inertia::render('Auth/MfaChallenge', [
            'challengeType' => session('mfa_challenge_type', 'totp'),
            'error' => session('error'),
        ]);
    }

    public function verify(Request $request): RedirectResponse
    {
        $request->validate([
            'code' => 'required|string|size:6',
        ]);

        $user = $request->user();
        if (!$user) {
            return redirect()->route('login');
        }

        $code = trim($request->input('code'));
        $isValid = $this->mfaManager->verifyUserCode($user, $code);

        if (!$isValid) {
            return back()->with('error', 'Kode autentikasi tidak valid atau telah kedaluwarsa.');
        }

        $request->session()->put('mfa_verified', true);
        $request->session()->forget('mfa_required');

        return redirect()->intended('/workspaces');
    }

    /**
     * Halaman pendaftaran TOTP. Secret disimpan di sesi sampai kode dikonfirmasi.
     */
    public function showSetup(Request $request): Response|RedirectResponse
    {
        $user = $request->user();
        if (!$user) {
            return redirect()->route('login');
        }

        $secret = (string) $request->session()->get('mfa_setup_secret', '');
        if ($secret === '') {
            $secret = $this->mfaManager->generateSecret();
            $request->session()->put('mfa_setup_secret', $secret);
        }

        return Inertia::render('Auth/MfaSetup', [
            'secret' => $secret,
            'otpauthUri' => $this->mfaManager->provisioningUri($secret, $user->email),
            'methods' => $user->mfaMethods()->get(['id', 'method_type', 'is_verified', 'last_used_at'])
                ->map(fn ($method) => [
                    'id' => $method->id,
                    'method_type' => $method->method_type,
                    'is_verified' => (bool) $method->is_verified,
                    'last_used_at' => $method->last_used_at?->toIso8601String(),
                ]),
            'status' => session('status'),
            'error' => session('error'),
        ]);
    }

    public function confirmSetup(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'code' => 'required|string|size:6',
        ]);

        $user = $request->user();
        if (!$user) {
            return redirect()->route('login');
        }

        $secret = (string) $request->session()->get('mfa_setup_secret', '');
        if ($secret === '') {
            return back()->with('error', 'Sesi pendaftaran MFA kedaluwarsa. Muat ulang halaman.');
        }

        if (!$this->mfaManager->verifyTotpCode($secret, trim($validated['code']))) {
            return back()->with('error', 'Kode TOTP tidak valid. Pastikan jam perangkat akurat.');
        }

        $user->mfaMethods()->where('method_type', 'totp')->delete();
        $user->mfaMethods()->create([
            'id' => (string) Str::uuid(),
            'method_type' => 'totp',
            'credential_identifier' => $user->email,
            'secret_encrypted' => Crypt::encryptString($secret),
            'is_verified' => true,
        ]);

        $request->session()->forget('mfa_setup_secret');
        $request->session()->put('mfa_verified', true);
        $request->session()->forget('mfa_required');

        return redirect()->intended('/workspaces')->with('status', 'Autentikasi dua faktor (TOTP) berhasil diaktifkan.');
    }

    public function destroyMethod(Request $request, string $id): RedirectResponse
    {
        $user = $request->user();
        if (!$user) {
            return redirect()->route('login');
        }

        $user->mfaMethods()->where('id', $id)->delete();
        $request->session()->forget('mfa_verified');

        return redirect()->route('mfa.setup')->with('status', 'Metode MFA dihapus.');
    }
}
