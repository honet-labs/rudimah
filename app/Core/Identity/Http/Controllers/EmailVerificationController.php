<?php

namespace App\Core\Identity\Http\Controllers;

use App\Core\Identity\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Inertia\Inertia;
use Inertia\Response;

class EmailVerificationController
{
    public function notice(Request $request): Response|RedirectResponse
    {
        $user = $request->user();

        if (!$user) {
            return redirect()->route('login');
        }

        if ($user->hasVerifiedEmail()) {
            return redirect()->intended('/workspaces');
        }

        return Inertia::render('Auth/VerifyEmail', [
            'email' => $user->email,
            'mailConfigured' => AuthController::hasConfiguredNotificationChannel(),
            'status' => session('status'),
            'error' => session('error'),
        ]);
    }

    public function verify(Request $request, string $id, string $hash): RedirectResponse
    {
        $user = User::findOrFail($id);

        // Tautan milik akun lain tidak boleh memverifikasi email saat sesi berbeda aktif.
        if ($request->user()?->id !== $user->id && !$request->user()?->is_super_admin) {
            abort(403, 'Tautan verifikasi ini bukan milik akun yang sedang masuk.');
        }

        if (!hash_equals(sha1($user->getEmailForVerification()), $hash)) {
            abort(403, 'Tautan verifikasi tidak valid.');
        }

        if (!$user->hasVerifiedEmail()) {
            $user->markEmailAsVerified();
        }

        return redirect()->intended('/workspaces')
            ->with('status', 'Alamat email berhasil diverifikasi.');
    }

    public function send(Request $request): RedirectResponse
    {
        $user = $request->user();

        if (!$user) {
            return redirect()->route('login');
        }

        if ($user->hasVerifiedEmail()) {
            return back()->with('status', 'Alamat email Anda sudah terverifikasi.');
        }

        if (!AuthController::hasConfiguredNotificationChannel()) {
            return back()->with('error', 'Kanal pengiriman email belum dikonfigurasi. Hubungi administrator platform untuk mengaktifkan SMTP.');
        }

        self::sendVerificationLink($user);

        return back()->with('status', 'Tautan verifikasi telah dikirim ke email Anda.');
    }

    /**
     * Kirim tautan verifikasi bertanda tangan (berlaku 60 menit).
     */
    public static function sendVerificationLink(User $user): void
    {
        $url = URL::temporarySignedRoute('verification.verify', now()->addMinutes(60), [
            'id' => $user->id,
            'hash' => sha1($user->getEmailForVerification()),
        ]);

        if (app()->environment('local', 'testing')) {
            Log::info("[RUDIMAH] [DEV ONLY] Tautan verifikasi email untuk {$user->email}: {$url}");
        }

        try {
            Mail::raw(
                "Halo {$user->full_name},\n\nSelamat datang di RUDIMAH. Konfirmasi alamat email Anda dengan membuka tautan berikut:\n{$url}\n\nTautan ini berlaku selama 60 menit. Jika Anda tidak mendaftar, abaikan email ini.",
                function ($message) use ($user) {
                    $message->to($user->email)
                        ->subject('Verifikasi Alamat Email RUDIMAH');
                }
            );
        } catch (\Throwable $e) {
            Log::warning('[RUDIMAH] Gagal mengirim email verifikasi: ' . $e->getMessage());
        }
    }
}
