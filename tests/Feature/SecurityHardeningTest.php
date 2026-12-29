<?php

namespace Tests\Feature;

use App\Core\AI\Providers\GeminiProvider;
use App\Core\AI\Services\PlatformAiService;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class SecurityHardeningTest extends TestCase
{
    public function test_gemini_key_is_sent_in_header_not_query_string(): void
    {
        config(['rudimah.ai.gemini_key' => 'rahasia-gemini']);
        Http::fake(['*' => Http::response([
            'candidates' => [['content' => ['parts' => [['text' => 'ok']]]]],
            'usageMetadata' => ['totalTokenCount' => 1],
        ])]);

        $result = (new GeminiProvider('rahasia-gemini'))->chat([['role' => 'user', 'content' => 'halo']]);

        $this->assertSame('ok', $result['content']);
        Http::assertSent(function ($request) {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

            return !isset($query['key'])
                && $request->hasHeader('x-goog-api-key', 'rahasia-gemini')
                && !str_contains($request->url(), 'rahasia-gemini');
        });
    }

    public function test_ai_endpoint_rejects_loopback_and_metadata_addresses(): void
    {
        foreach ([
            'http://127.0.0.1:11434/v1',
            'http://169.254.169.254/latest/meta-data',
            'http://0.0.0.0:8080',
            'http://[::1]:8080',
            'http://[::ffff:127.0.0.1]:8080/v1',
            'http://[::ffff:169.254.169.254]/latest',
        ] as $endpoint) {
            try {
                PlatformAiService::assertSafeCustomEndpoint($endpoint);
                $this->fail("Endpoint internal diterima: {$endpoint}");
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('api_endpoint', $e->errors());
            }
        }

        PlatformAiService::assertSafeCustomEndpoint('https://8.8.8.8/v1');
    }

    public function test_outbound_url_guard_blocks_local_forms_but_allows_private_agents(): void
    {
        $guard = \App\Shared\Helpers\SafeOutboundUrl::class;

        foreach ([
            'http://[::ffff:127.0.0.1]:8080/v1',
            'http://[::]:8080/v1',
            'http://[fe80::1]:8080/v1',
            'http://127.0.0.2/v1',
            'ftp://8.8.8.8/v1',
            'not-a-url',
        ] as $url) {
            $this->assertTrue($guard::targetsLocalHost($url), "Harus ditolak: {$url}");
        }

        foreach (['https://8.8.8.8/v1', 'http://10.20.0.5:11434/v1'] as $url) {
            $this->assertFalse($guard::targetsLocalHost($url), "Harus diizinkan: {$url}");
        }
    }

    public function test_deployment_files_keep_security_hardening(): void
    {
        $compose = file_get_contents(base_path('docker-compose.yml'));
        $this->assertStringContainsString('--requirepass', $compose);

        $update = file_get_contents(base_path('update.sh'));
        $this->assertStringNotContainsString('GRANT ALL PRIVILEGES ON *.*', $update);
        $this->assertStringContainsString('REDIS_PASSWORD', $update);

        // Sesi menyimpan secret TOTP & kode pemulihan, jadi wajib terenkripsi juga pada instalasi baru.
        $this->assertStringContainsString('SESSION_ENCRYPT=true', file_get_contents(base_path('installer.sh')));
        $this->assertStringContainsString('SESSION_ENCRYPT=true', $update);
        $this->assertStringContainsString('SESSION_ENCRYPT=true', file_get_contents(base_path('.env.example')));

        $this->assertStringContainsString('/backups', file_get_contents(base_path('.gitignore')));
        $this->assertStringContainsString('backups', file_get_contents(base_path('.dockerignore')));

        $nginx = file_get_contents(base_path('docker/nginx/app.conf'));
        $this->assertStringContainsString('location ^~ /uploads/', $nginx);
        $this->assertStringContainsString('deny all;', $nginx);
    }
}
