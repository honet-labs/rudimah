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
        foreach (['http://127.0.0.1:11434/v1', 'http://169.254.169.254/latest/meta-data', 'http://0.0.0.0:8080', 'http://[::1]:8080'] as $endpoint) {
            try {
                PlatformAiService::assertSafeCustomEndpoint($endpoint);
                $this->fail("Endpoint internal diterima: {$endpoint}");
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('api_endpoint', $e->errors());
            }
        }

        PlatformAiService::assertSafeCustomEndpoint('https://8.8.8.8/v1');
    }

    public function test_deployment_files_keep_security_hardening(): void
    {
        $compose = file_get_contents(base_path('docker-compose.yml'));
        $this->assertStringContainsString('--requirepass', $compose);

        $update = file_get_contents(base_path('update.sh'));
        $this->assertStringNotContainsString('GRANT ALL PRIVILEGES ON *.*', $update);
        $this->assertStringContainsString('REDIS_PASSWORD', $update);

        $this->assertStringContainsString('/backups', file_get_contents(base_path('.gitignore')));
        $this->assertStringContainsString('backups', file_get_contents(base_path('.dockerignore')));

        $nginx = file_get_contents(base_path('docker/nginx/app.conf'));
        $this->assertStringContainsString('location ^~ /uploads/', $nginx);
        $this->assertStringContainsString('deny all;', $nginx);
    }
}
