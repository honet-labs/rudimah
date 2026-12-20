<?php

namespace Tests\Feature;

use App\Core\AI\AiProviderManager;
use App\Core\AI\Providers\HermesProvider;
use App\Core\AI\Providers\OpenClawProvider;
use App\Core\AI\Services\PlatformAiService;
use App\Core\Identity\Models\SystemSetting;
use App\Core\Identity\Models\User;
use App\Core\MFA\Models\MfaMethod;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class PlatformAiProviderTest extends TestCase
{
    private function superAdmin(): User
    {
        $user = User::create([
            'id' => (string) Str::uuid(),
            'email' => 'admin-ai-' . Str::uuid() . '@test.local',
            'full_name' => 'Administrator Platform',
            'password' => 'rahasia-uji',
            'is_active' => true,
            'is_super_admin' => true,
        ]);

        MfaMethod::create([
            'id' => (string) Str::uuid(),
            'user_id' => $user->id,
            'method_type' => 'totp',
            'credential_identifier' => 'platform-admin',
            'is_verified' => true,
        ]);

        return $user;
    }

    public function test_super_admin_can_activate_hermes_and_store_openclaw_credentials(): void
    {
        $user = $this->superAdmin();

        $this->actingAs($user)
            ->withSession(['mfa_verified' => true])
            ->post('/admin/ai', [
                'active_provider' => 'hermes',
                'is_enabled' => true,
                'hermes' => [
                    'api_endpoint' => 'http://127.0.0.1:11434/v1',
                    'api_key' => '',
                    'model' => 'hermes3:8b',
                ],
                'openclaw' => [
                    'api_endpoint' => 'http://127.0.0.1:8080/v1',
                    'api_key' => 'openclaw-token',
                    'model' => 'openclaw-agent-v1',
                ],
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $settings = PlatformAiService::getSettings();

        $this->assertSame('hermes', $settings['active_provider']);
        $this->assertSame('hermes3:8b', $settings['providers']['hermes']['model']);
        $this->assertSame('http://127.0.0.1:11434/v1', $settings['providers']['hermes']['api_endpoint']);
        $this->assertTrue($settings['providers']['openclaw']['is_configured']);
        $this->assertSame('hermes', config('rudimah.ai.default_provider'));
        $this->assertSame('http://127.0.0.1:11434/v1', config('rudimah.ai.hermes_endpoint'));
        $this->assertSame('openclaw-token', SystemSetting::get('ai_openclaw_key'));

        $this->assertInstanceOf(HermesProvider::class, (new AiProviderManager())->resolve());
    }

    public function test_unknown_provider_is_rejected_by_platform_validation(): void
    {
        $user = $this->superAdmin();

        $this->actingAs($user)
            ->withSession(['mfa_verified' => true])
            ->post('/admin/ai', ['active_provider' => 'penyedia-tidak-dikenal'])
            ->assertSessionHasErrors('active_provider');
    }

    public function test_openclaw_resolves_after_switching_active_provider(): void
    {
        PlatformAiService::saveSettings([
            'active_provider' => 'openclaw',
            'openclaw' => [
                'api_endpoint' => 'http://127.0.0.1:8080/v1',
                'api_key' => 'openclaw-token',
                'model' => 'openclaw-agent-v1',
            ],
        ]);

        $this->assertSame('openclaw', PlatformAiService::getSettings()['active_provider']);
        $this->assertInstanceOf(OpenClawProvider::class, (new AiProviderManager())->resolve());
    }

    public function test_connection_test_reaches_keyless_local_hermes_endpoint(): void
    {
        Http::fake([
            '127.0.0.1:11434/v1/chat/completions' => Http::response([
                'choices' => [['message' => ['content' => 'Halo, koneksi berhasil.']]],
                'usage' => ['total_tokens' => 12],
            ]),
        ]);

        $result = PlatformAiService::testConnection('hermes', 'http://127.0.0.1:11434/v1', null, 'hermes3:8b');

        $this->assertTrue($result['success'], $result['message'] ?? '');
        $this->assertSame('hermes', $result['provider']);

        Http::assertSent(fn ($request) => $request->url() === 'http://127.0.0.1:11434/v1/chat/completions'
            && !$request->hasHeader('Authorization'));
    }

    public function test_model_detection_uses_openai_compatible_models_endpoint(): void
    {
        Http::fake([
            '127.0.0.1:8080/v1/models' => Http::response([
                'data' => [['id' => 'openclaw-agent-v1'], ['id' => 'text-embedding-3-small']],
            ]),
        ]);

        $result = PlatformAiService::fetchAvailableModels('openclaw', 'http://127.0.0.1:8080/v1', 'openclaw-token');

        $this->assertTrue($result['success'], $result['message'] ?? '');
        $this->assertSame('openclaw', $result['provider']);
        $this->assertSame(['openclaw-agent-v1'], array_column($result['models'], 'id'));
    }
}
