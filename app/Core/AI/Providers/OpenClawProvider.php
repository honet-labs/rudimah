<?php

namespace App\Core\AI\Providers;

use App\Core\AI\Contracts\AiProviderInterface;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class OpenClawProvider implements AiProviderInterface
{
    protected ?string $apiKey;
    protected string $defaultModel;
    protected string $apiBaseUrl;

    public function __construct(?string $apiKey = null, string $defaultModel = 'openclaw-agent-v1', ?string $apiBaseUrl = null)
    {
        $this->apiKey = $apiKey ?: (string) config('rudimah.ai.openclaw_key', env('OPENCLAW_API_KEY', ''));
        $this->defaultModel = $defaultModel;
        $this->apiBaseUrl = rtrim($apiBaseUrl ?: config('rudimah.ai.openclaw_endpoint', env('OPENCLAW_API_ENDPOINT', 'http://localhost:8080/v1')), '/');
    }

    public function getName(): string
    {
        return 'openclaw';
    }

    public function chat(array $messages, array $options = []): array
    {
        $model = $options['model'] ?? $this->defaultModel;
        $endpoint = rtrim($options['api_endpoint'] ?? $this->apiBaseUrl, '/');

        try {
            $formattedMessages = [];
            foreach ($messages as $msg) {
                $formattedMessages[] = [
                    'role' => $msg['role'],
                    'content' => $msg['content'],
                ];
            }

            $req = Http::withoutRedirecting()->timeout(40);
            if (!empty($this->apiKey)) {
                $req = $req->withToken($this->apiKey);
            }

            $response = $req->post("{$endpoint}/chat/completions", [
                'model' => $model,
                'messages' => $formattedMessages,
                'temperature' => $options['temperature'] ?? 0.5,
            ]);

            if ($response->successful()) {
                $data = $response->json();
                $content = $data['choices'][0]['message']['content'] ?? '';
                $tokens = $data['usage']['total_tokens'] ?? 0;

                return [
                    'content' => $content,
                    'model' => $model,
                    'tokens_used' => (int) $tokens,
                    'metadata' => [
                        'provider' => 'openclaw',
                        'endpoint' => $endpoint,
                    ],
                ];
            }

            $status = $response->status();
            $errBody = mb_strimwidth($response->body(), 0, 300, '...');
            Log::warning('OpenClaw agent returned non-200', ['status' => $status, 'endpoint' => $endpoint, 'body' => $errBody]);

            throw new \RuntimeException("Permintaan ke OpenClaw ({$endpoint}) gagal (HTTP {$status}): {$errBody}");
        } catch (\Throwable $e) {
            Log::error('OpenClaw API exception: ' . $e->getMessage(), ['endpoint' => $endpoint]);
            throw $e;
        }
    }

    public function extractReceipt(string $fileBase64, string $mimeType, array $options = []): array
    {
        throw new \RuntimeException('OpenClaw Agent difokuskan untuk otomatisasi tugas dan belum mendukung ekstraksi kuitansi gambar.');
    }
}
