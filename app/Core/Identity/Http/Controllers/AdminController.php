<?php

namespace App\Core\Identity\Http\Controllers;

use App\Core\AI\Services\PlatformAiService;
use App\Core\Applications\AppRegistry;
use App\Core\Identity\Models\User;
use App\Core\Notifications\Services\PlatformNotificationService;
use App\Core\Tenancy\Models\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class AdminController
{
    private function getCommonAdminProps(Request $request): array
    {
        $user = $request->user();
        if (!$user->is_super_admin) {
            abort(403, 'Hanya Administrator Platform yang memiliki akses ke halaman ini.');
        }

        // Resolve ruang kerja aktif/default bagi admin untuk navigasi aplikasi yang valid
        $defaultTenant = null;
        $sessionTenantSlug = session('current_tenant_slug');
        if ($sessionTenantSlug) {
            $defaultTenant = Tenant::where('slug', $sessionTenantSlug)->where('status', 'active')->first();
        }

        if (!$defaultTenant) {
            $membership = $user->memberships()->where('status', 'active')->with('tenant')->first();
            if ($membership && $membership->tenant && $membership->tenant->status === 'active') {
                $defaultTenant = $membership->tenant;
            }
        }

        if (!$defaultTenant) {
            $defaultTenant = Tenant::where('status', 'active')->first();
        }

        $tenantPayload = $defaultTenant ? [
            'id' => $defaultTenant->id,
            'name' => $defaultTenant->name,
            'slug' => $defaultTenant->slug,
            'status' => $defaultTenant->status,
            'role' => 'admin',
        ] : null;

        return [
            'user' => [
                'id' => $user->id,
                'name' => $user->full_name,
                'email' => $user->email,
                'has_mfa' => (bool) $user->mfaMethods()->where('is_verified', true)->exists(),
            ],
            'tenant' => $tenantPayload,
            'status' => session('status'),
            'error' => session('error'),
        ];
    }

    public function dashboard(Request $request): Response
    {
        $common = $this->getCommonAdminProps($request);

        $totalTenants = Tenant::count();
        $totalUsers = User::count();

        $recentTenants = Tenant::withCount('memberships')->latest()->limit(5)->get()->map(function ($t) {
            return [
                'id' => $t->id,
                'name' => $t->name,
                'slug' => $t->slug,
                'status' => $t->status,
                'members_count' => $t->memberships_count,
                'created_at' => $t->created_at?->toDateString(),
            ];
        });

        $recentUsers = User::withCount('memberships')->latest()->limit(5)->get()->map(function ($u) {
            return [
                'id' => $u->id,
                'name' => $u->full_name,
                'email' => $u->email,
                'is_super_admin' => (bool) $u->is_super_admin,
                'has_mfa' => (bool) $u->mfaMethods()->where('is_verified', true)->exists(),
                'workspaces_count' => $u->memberships_count,
                'created_at' => $u->created_at?->toDateString(),
            ];
        });

        $notificationSettings = PlatformNotificationService::getSettings();
        $aiSettings = PlatformAiService::getSettings();
        $appsList = AppRegistry::all();

        return Inertia::render('Admin/Dashboard', array_merge($common, [
            'systemStats' => [
                'totalTenants' => $totalTenants,
                'totalUsers' => $totalUsers,
                'dbEngine' => 'MariaDB 11 (InnoDB)',
                'redisConnected' => true,
                'appVersion' => '1.0.0-rudimah',
            ],
            'recentTenants' => $recentTenants,
            'recentUsers' => $recentUsers,
            'aiSettings' => $aiSettings,
            'notificationSettings' => $notificationSettings,
            'appsList' => $appsList,
        ]));
    }

    public function workspaces(Request $request): Response
    {
        $common = $this->getCommonAdminProps($request);

        $tenantsList = Tenant::withCount('memberships')->latest()->get()->map(function ($t) {
            return [
                'id' => $t->id,
                'name' => $t->name,
                'slug' => $t->slug,
                'status' => $t->status,
                'members_count' => $t->memberships_count,
                'created_at' => $t->created_at?->toDateString(),
            ];
        });

        return Inertia::render('Admin/Workspaces', array_merge($common, [
            'tenantsList' => $tenantsList,
        ]));
    }

    public function users(Request $request): Response
    {
        $common = $this->getCommonAdminProps($request);

        $usersList = User::withCount('memberships')->latest()->get()->map(function ($u) {
            return [
                'id' => $u->id,
                'name' => $u->full_name,
                'email' => $u->email,
                'is_super_admin' => (bool) $u->is_super_admin,
                'has_mfa' => (bool) $u->mfaMethods()->where('is_verified', true)->exists(),
                'workspaces_count' => $u->memberships_count,
                'created_at' => $u->created_at?->toDateString(),
            ];
        });

        return Inertia::render('Admin/Users', array_merge($common, [
            'usersList' => $usersList,
        ]));
    }

    public function ai(Request $request): Response
    {
        $common = $this->getCommonAdminProps($request);
        $aiSettings = PlatformAiService::getSettings();

        return Inertia::render('Admin/Ai', array_merge($common, [
            'aiSettings' => $aiSettings,
        ]));
    }

    public function notifications(Request $request): Response
    {
        $common = $this->getCommonAdminProps($request);
        $notificationSettings = PlatformNotificationService::getSettings();

        return Inertia::render('Admin/Notifications', array_merge($common, [
            'notificationSettings' => $notificationSettings,
        ]));
    }

    public function apps(Request $request): Response
    {
        $common = $this->getCommonAdminProps($request);
        $appsList = AppRegistry::all();

        return Inertia::render('Admin/Apps', array_merge($common, [
            'appsList' => $appsList,
        ]));
    }

    /**
     * Simpan konfigurasi pengiriman notifikasi (Email SMTP, WAHA WhatsApp, Telegram).
     */
    public function updateNotifications(Request $request): RedirectResponse
    {
        $user = $request->user();
        if (!$user->is_super_admin) {
            abort(403, 'Hanya Administrator Platform yang memiliki izin mengubah konfigurasi sistem.');
        }

        $validated = $request->validate([
            'mail' => 'nullable|array',
            'mail.enabled' => 'nullable|boolean',
            'mail.host' => 'nullable|string|max:255',
            'mail.port' => 'nullable|integer|min:1|max:65535',
            'mail.username' => 'nullable|string|max:255',
            'mail.password' => 'nullable|string|max:255',
            'mail.encryption' => 'nullable|string|in:tls,ssl,none',
            'mail.from_address' => 'nullable|email|max:255',
            'mail.from_name' => 'nullable|string|max:255',

            'telegram' => 'nullable|array',
            'telegram.enabled' => 'nullable|boolean',
            'telegram.bot_token' => 'nullable|string|max:255',
            'telegram.bot_username' => 'nullable|string|max:255',
            'telegram.default_group' => 'nullable|string|max:255',

            'whatsapp' => 'nullable|array',
            'whatsapp.enabled' => 'nullable|boolean',
            'whatsapp.waha_api_url' => 'nullable|url|max:255',
            'whatsapp.waha_api_key' => 'nullable|string|max:255',
            'whatsapp.waha_session' => 'nullable|string|max:100',
            'whatsapp.default_group' => 'nullable|string|max:255',
        ]);

        PlatformNotificationService::saveSettings($validated);

        return back()->with('status', 'Konfigurasi notifikasi platform berhasil disimpan dan diterapkan untuk semua ruang.');
    }

    /**
     * Jalankan uji coba pengiriman atau koneksi kanal notifikasi terpilih.
     */
    public function testNotification(Request $request): RedirectResponse
    {
        $user = $request->user();
        if (!$user->is_super_admin) {
            abort(403, 'Hanya Administrator Platform yang memiliki izin menguji kanal notifikasi.');
        }

        $validated = $request->validate([
            'channel' => 'required|in:mail,telegram,whatsapp',
            'target' => 'nullable|string|max:255',
        ]);

        $channel = $validated['channel'];
        $target = $validated['target'] ?? null;

        if ($channel === 'mail') {
            $recipient = !empty($target) ? trim($target) : $user->email;
            $res = PlatformNotificationService::testEmail($recipient);
        } elseif ($channel === 'telegram') {
            $res = PlatformNotificationService::testTelegram($target);
        } else {
            $res = PlatformNotificationService::testWhatsApp($target);
        }

        if ($res['success']) {
            return back()->with('status', $res['message']);
        }

        return back()->with('error', $res['message']);
    }

    /**
     * Simpan konfigurasi penyedia AI terpusat platform (Gemini, OpenAI, Claude, 9Router).
     */
    public function updateAi(Request $request): RedirectResponse
    {
        $user = $request->user();
        if (!$user->is_super_admin) {
            abort(403, 'Hanya Administrator Platform yang memiliki izin mengubah konfigurasi AI.');
        }

        $validated = $request->validate([
            'active_provider' => 'required|string|in:gemini,openai,claude,9router,hermes,openclaw',
            'is_enabled' => 'nullable|boolean',
            'gemini' => 'nullable|array',
            'gemini.api_key' => 'nullable|string|max:255',
            'gemini.api_endpoint' => 'nullable|string|max:255',
            'gemini.model' => 'nullable|string|max:100',

            'openai' => 'nullable|array',
            'openai.api_key' => 'nullable|string|max:255',
            'openai.api_endpoint' => 'nullable|string|max:255',
            'openai.model' => 'nullable|string|max:100',

            'claude' => 'nullable|array',
            'claude.api_key' => 'nullable|string|max:255',
            'claude.api_endpoint' => 'nullable|string|max:255',
            'claude.model' => 'nullable|string|max:100',

            '9router' => 'nullable|array',
            '9router.api_key' => 'nullable|string|max:255',
            '9router.api_endpoint' => 'nullable|string|max:255',
            '9router.model' => 'nullable|string|max:100',

            'hermes' => 'nullable|array',
            'hermes.api_key' => 'nullable|string|max:255',
            'hermes.api_endpoint' => 'nullable|string|max:255',
            'hermes.model' => 'nullable|string|max:100',

            'openclaw' => 'nullable|array',
            'openclaw.api_key' => 'nullable|string|max:255',
            'openclaw.api_endpoint' => 'nullable|string|max:255',
            'openclaw.model' => 'nullable|string|max:100',
        ]);

        PlatformAiService::saveSettings($validated);

        return back()->with('status', 'Konfigurasi Penyedia AI Platform berhasil disimpan dan diterapkan untuk seluruh ruang.');
    }

    /**
     * Uji coba koneksi ke penyedia AI platform terpilih.
     */
    public function testAi(Request $request): \Illuminate\Http\JsonResponse|RedirectResponse
    {
        $user = $request->user();
        if (!$user->is_super_admin) {
            abort(403, 'Hanya Administrator Platform yang memiliki izin menguji koneksi AI.');
        }

        $validated = $request->validate([
            'provider' => 'required|string|in:gemini,openai,claude,9router,hermes,openclaw',
            'api_endpoint' => 'nullable|string|max:255',
            'api_key' => 'nullable|string|max:255',
            'model' => 'nullable|string|max:100',
        ]);

        // Endpoint kustom dari form wajib lolos pemeriksaan SSRF sebelum server memanggilnya.
        if (!empty($validated['api_endpoint'])) {
            try {
                PlatformAiService::assertSafeCustomEndpoint($validated['api_endpoint']);
            } catch (\Illuminate\Validation\ValidationException $e) {
                $msg = $e->getMessage();
                return $request->wantsJson() || $request->ajax()
                    ? response()->json(['success' => false, 'message' => $msg], 422)
                    : back()->with('error', $msg);
            }
        }

        $res = PlatformAiService::testConnection(
            $validated['provider'],
            $validated['api_endpoint'] ?? null,
            $validated['api_key'] ?? null,
            $validated['model'] ?? null
        );

        if ($request->wantsJson() || $request->ajax()) {
            return response()->json($res, $res['success'] ? 200 : 422);
        }

        if ($res['success']) {
            return back()->with('status', $res['message']);
        }

        return back()->with('error', $res['message']);
    }

    /**
     * Deteksi daftar model yang tersedia untuk penyedia AI tertentu.
     */
    public function detectAiModels(Request $request): JsonResponse
    {
        $user = $request->user();
        if (!$user->is_super_admin) {
            abort(403, 'Hanya Administrator Platform yang memiliki izin mendeteksi model AI.');
        }

        $validated = $request->validate([
            'provider' => 'required|string|in:gemini,openai,claude,9router,hermes,openclaw',
            'api_endpoint' => 'nullable|string|max:255',
            'api_key' => 'nullable|string|max:255',
        ]);

        if (!empty($validated['api_endpoint'])) {
            PlatformAiService::assertSafeCustomEndpoint($validated['api_endpoint']);
        }

        $res = PlatformAiService::fetchAvailableModels(
            $validated['provider'],
            $validated['api_endpoint'] ?? null,
            $validated['api_key'] ?? null
        );

        return response()->json($res, $res['success'] ? 200 : 422);
    }
}
