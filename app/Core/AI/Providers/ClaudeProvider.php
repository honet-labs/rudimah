<?php

namespace App\Core\AI\Providers;

use App\Core\AI\Contracts\AiProviderInterface;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class ClaudeProvider implements AiProviderInterface
{
    protected string $apiKey;
    protected string $defaultModel;
    protected string $apiBaseUrl;

    public function __construct(?string $apiKey = null, ?string $defaultModel = null, ?string $apiBaseUrl = null)
    {
        $this->apiKey = $apiKey ?: (string) config('rudimah.ai.claude_key', env('CLAUDE_API_KEY', ''));
        $this->defaultModel = $defaultModel ?: config('rudimah.ai.claude_model', 'claude-3-5-sonnet-20241022');
        $this->apiBaseUrl = rtrim($apiBaseUrl ?: config('rudimah.ai.claude_endpoint', env('CLAUDE_API_ENDPOINT', 'https://api.anthropic.com/v1')), '/');
    }

    public function getName(): string
    {
        return 'claude';
    }

    public function chat(array $messages, array $options = []): array
    {
        $model = !empty($options['model']) ? $options['model'] : $this->defaultModel;
        $endpoint = !empty($options['api_endpoint']) ? rtrim($options['api_endpoint'], '/') : $this->apiBaseUrl;

        if (empty($endpoint)) {
            $endpoint = rtrim(config('rudimah.ai.claude_endpoint', 'https://api.anthropic.com/v1'), '/');
        }

        $apiKey = !empty($this->apiKey) ? $this->apiKey : (string) config('rudimah.ai.claude_key', '');

        if (empty($apiKey)) {
            throw new \RuntimeException('Kunci API Anthropic Claude belum dikonfigurasi di Pusat Konfigurasi AI Platform.');
        }

        $systemPrompt = '';
        $formattedMessages = [];

        foreach ($messages as $msg) {
            if ($msg['role'] === 'system') {
                $systemPrompt .= ($systemPrompt ? "\n\n" : '') . self::flattenText($msg['content']);
                continue;
            }

            $content = $msg['content'];
            if (is_array($content)) {
                $blocks = [];
                foreach ($content as $part) {
                    if (!is_array($part)) {
                        continue;
                    }
                    if (($part['type'] ?? '') === 'text') {
                        $blocks[] = ['type' => 'text', 'text' => (string) ($part['text'] ?? '')];
                    } elseif (($part['type'] ?? '') === 'image_url') {
                        $dataUrl = $part['image_url']['url'] ?? ($part['image_url'] ?? '');
                        if (is_string($dataUrl) && preg_match('#^data:([^;]+);base64,(.+)$#s', $dataUrl, $m)) {
                            $blocks[] = [
                                'type' => 'image',
                                'source' => [
                                    'type' => 'base64',
                                    'media_type' => $m[1],
                                    'data' => $m[2],
                                ],
                            ];
                        }
                    }
                }
                $content = $blocks !== [] ? $blocks : '';
            }

            $formattedMessages[] = [
                'role' => $msg['role'] === 'user' ? 'user' : 'assistant',
                'content' => $content,
            ];
        }

        if (empty($formattedMessages)) {
            $formattedMessages[] = ['role' => 'user', 'content' => 'Halo'];
        }

        $url = $this->buildMessagesUrl($endpoint);
        // Model lama (3-haiku/3-opus) menolak max_tokens di atas 4096.
        // shortcut: peta model ini hanya menutup keluarga 3.x; perbarui bila model baru punya batas lain.
        $maxTokens = min((int) ($options['max_tokens'] ?? 8192), preg_match('/3-(haiku|opus)/i', $model) ? 4096 : 8192);
        $payload = [
            'model' => $model,
            'max_tokens' => $maxTokens,
            'messages' => $formattedMessages,
            'temperature' => (float) ($options['temperature'] ?? 0.7),
        ];

        if (!empty($systemPrompt)) {
            $payload['system'] = $systemPrompt;
        }

        try {
            $response = Http::withHeaders([
                'x-api-key' => $apiKey,
                'anthropic-version' => '2023-06-01',
                'content-type' => 'application/json',
            ])->withoutRedirecting()->timeout(45)->post($url, $payload);
        } catch (\Throwable $e) {
            Log::error('Claude API exception', ['error' => $e->getMessage()]);
            throw new \RuntimeException("Gagal menghubungi Anthropic Claude API ({$url}): " . $e->getMessage());
        }

        if ($response->successful()) {
            $data = $response->json();
            $content = '';
            if (!empty($data['content']) && is_array($data['content'])) {
                foreach ($data['content'] as $block) {
                    if (($block['type'] ?? '') === 'text') {
                        $content .= $block['text'] ?? '';
                    }
                }
            }

            $usage = $data['usage'] ?? [];
            $tokens = (int) (($usage['input_tokens'] ?? 0) + ($usage['output_tokens'] ?? 0));

            if (empty(trim($content))) {
                throw new \RuntimeException("Model Anthropic Claude ({$model}) mengembalikan respon kosong.");
            }

            return [
                'content' => $content,
                'model' => $model,
                'tokens_used' => $tokens,
                'metadata' => [
                    'provider' => 'claude',
                    'id' => $data['id'] ?? null,
                ],
            ];
        }

        $status = $response->status();
        $errBody = mb_strimwidth($response->body(), 0, 300, '...');
        Log::warning('Anthropic Claude API error', [
            'status' => $status,
            'body' => $errBody,
        ]);

        throw new \RuntimeException("Permintaan ke Anthropic Claude gagal (HTTP {$status}): {$errBody}");
    }

    protected static function flattenText(mixed $content): string
    {
        if (!is_array($content)) {
            return (string) $content;
        }

        $parts = [];
        foreach ($content as $part) {
            if (is_array($part) && ($part['type'] ?? '') === 'text') {
                $parts[] = (string) ($part['text'] ?? '');
            }
        }

        return implode("\n", $parts);
    }

    public function extractReceipt(string $fileBase64, string $mimeType, array $options = []): array
    {
        $model = !empty($options['model']) ? $options['model'] : $this->defaultModel;
        $endpoint = !empty($options['api_endpoint']) ? rtrim($options['api_endpoint'], '/') : $this->apiBaseUrl;

        if (empty($endpoint)) {
            $endpoint = rtrim(config('rudimah.ai.claude_endpoint', 'https://api.anthropic.com/v1'), '/');
        }

        $apiKey = !empty($this->apiKey) ? $this->apiKey : (string) config('rudimah.ai.claude_key', '');

        if (empty($apiKey)) {
            throw new \RuntimeException('Kunci API Anthropic Claude belum dikonfigurasi di Pusat Konfigurasi AI Platform.');
        }

        $normalizedMime = strtolower(trim($mimeType));
        if ($normalizedMime === 'image/jpg' || $normalizedMime === 'image/pjpeg') {
            $normalizedMime = 'image/jpeg';
        }

        $url = $this->buildMessagesUrl($endpoint);
        $prompt = 'Ekstrak data kuitansi atau struk belanja berikut ke dalam format JSON murni tanpa markdown wrapper. Satuan Rupiah integer tanpa sen.
Format JSON wajib:
{
  "merchant_name": "string",
  "receipt_number": "string",
  "transaction_date": "YYYY-MM-DD",
  "currency": "Rp",
  "subtotal_minor": 0,
  "tax_minor": 0,
  "service_charge_minor": 0,
  "discount_minor": 0,
  "total_minor": 0,
  "items": [
    {
      "item_name": "string",
      "quantity": 1,
      "price_minor": 0,
      "discount_minor": 0,
      "total_minor": 0
    }
  ]
}';

        $prompt .= \App\Modules\Pekan\Services\ReceiptDataNormalizer::instructions();
        $payload = [
            'model' => $model,
            'max_tokens' => 4096,
            'messages' => [
                [
                    'role' => 'user',
                    'content' => [
                        [
                            'type' => 'image',
                            'source' => [
                                'type' => 'base64',
                                'media_type' => $normalizedMime,
                                'data' => $fileBase64,
                            ],
                        ],
                        [
                            'type' => 'text',
                            'text' => $prompt,
                        ],
                    ],
                ],
            ],
        ];

        try {
            $response = Http::withHeaders([
                'x-api-key' => $apiKey,
                'anthropic-version' => '2023-06-01',
                'content-type' => 'application/json',
            ])->withoutRedirecting()->timeout(80)->retry(2, 500, static fn ($error) =>
                $error instanceof \Illuminate\Http\Client\ConnectionException ||
                ($error instanceof \Illuminate\Http\Client\RequestException && in_array($error->response->status(), [429, 502, 503, 504])), throw: false)->post($url, $payload);
        } catch (\Throwable $e) {
            Log::error('Claude Vision exception', ['error' => $e->getMessage()]);
            if (str_contains(strtolower($e->getMessage()), 'timed out') || str_contains(strtolower($e->getMessage()), 'timeout') || str_contains(strtolower($e->getMessage()), '28')) {
                throw new \RuntimeException("Pemindaian struk melebihi batas waktu (80 detik). Model '{$model}' pada Anthropic Claude kemungkinan sedang mengalami antrian tinggi atau tidak mendukung vision.");
            }
            throw new \RuntimeException("Gagal menghubungi model Vision Anthropic Claude: " . $e->getMessage());
        }

        if ($response->successful()) {
            $data = $response->json();
            $rawText = '';
            if (!empty($data['content']) && is_array($data['content'])) {
                foreach ($data['content'] as $block) {
                    if (($block['type'] ?? '') === 'text') {
                        $rawText .= $block['text'] ?? '';
                    }
                }
            }

            $cleanJson = preg_replace('/```(?:json)?\s*([\s\S]*?)\s*```/', '$1', trim($rawText));
            if (preg_match('/\{[\s\S]*\}/', $cleanJson, $matches)) {
                $parsed = json_decode($matches[0], true);
                if (is_array($parsed)) {
                    return \App\Modules\Pekan\Services\ReceiptDataNormalizer::normalize($parsed);
                }
            }
            throw new \RuntimeException('Respon Anthropic Claude tidak menghasilkan JSON kuitansi yang valid.');
        }

        $status = $response->status();
        $errData = $response->json();
        $errMsg = $errData['error']['message'] ?? $errData['message'] ?? mb_strimwidth($response->body(), 0, 300, '...');

        if (
            str_contains(strtolower($errMsg), 'image') ||
            str_contains(strtolower($errMsg), 'vision') ||
            str_contains(strtolower($errMsg), 'not support') ||
            str_contains(strtolower($errMsg), 'unsupported')
        ) {
            throw new \RuntimeException("Model AI '{$model}' tidak mendukung fitur vision / pemindaian gambar (pesan Anthropic Claude: {$errMsg}). Silakan pilih model yang mendukung vision di Administrasi Sistem.");
        }

        throw new \RuntimeException("Pemindaian OCR Anthropic Claude gagal (HTTP {$status}): {$errMsg}");
    }


    protected function buildMessagesUrl(string $endpoint): string
    {
        $clean = rtrim($endpoint, '/');
        if (empty($clean)) {
            $clean = rtrim(config('rudimah.ai.claude_endpoint', 'https://api.anthropic.com/v1'), '/');
        }
        if (str_ends_with($clean, '/messages')) {
            return $clean;
        }
        if (str_ends_with($clean, '/v1')) {
            return "{$clean}/messages";
        }
        return "{$clean}/v1/messages";
    }
}
