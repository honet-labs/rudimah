<?php

namespace App\Core\AI\Providers;

use App\Core\AI\Contracts\AiProviderInterface;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class GeminiProvider implements AiProviderInterface
{
    protected string $apiKey;
    protected string $defaultModel;

    public function __construct(?string $apiKey = null, ?string $defaultModel = null)
    {
        $this->apiKey = $apiKey ?: (string) config('rudimah.ai.gemini_key', env('GEMINI_API_KEY', ''));
        $this->defaultModel = $defaultModel ?: config('rudimah.ai.gemini_model', 'gemini-1.5-flash');
    }

    public function getName(): string
    {
        return 'gemini';
    }

    public function chat(array $messages, array $options = []): array
    {
        $model = $options['model'] ?? $this->defaultModel;

        $apiKey = !empty($this->apiKey) ? $this->apiKey : (string) config('rudimah.ai.gemini_key', '');

        if (empty($apiKey)) {
            throw new \RuntimeException('Kunci API Google Gemini belum dikonfigurasi di Pusat Konfigurasi AI Platform.');
        }

        $contents = [];
        $systemInstruction = null;

        foreach ($messages as $msg) {
            if ($msg['role'] === 'system') {
                if (!empty($systemInstruction)) {
                    $systemInstruction['parts'][] = ['text' => self::flattenText($msg['content'])];
                } else {
                    $systemInstruction = ['parts' => [['text' => self::flattenText($msg['content'])]]];
                }
                continue;
            }

            $parts = [];
            if (is_array($msg['content'])) {
                foreach ($msg['content'] as $part) {
                    if (!is_array($part)) {
                        continue;
                    }
                    if (($part['type'] ?? '') === 'text') {
                        $parts[] = ['text' => (string) ($part['text'] ?? '')];
                    } elseif (($part['type'] ?? '') === 'image_url') {
                        $dataUrl = $part['image_url']['url'] ?? ($part['image_url'] ?? '');
                        if (is_string($dataUrl) && preg_match('#^data:([^;]+);base64,(.+)$#s', $dataUrl, $m)) {
                            $parts[] = ['inlineData' => ['mimeType' => $m[1], 'data' => $m[2]]];
                        }
                    }
                }
            } else {
                $parts[] = ['text' => (string) $msg['content']];
            }

            $contents[] = [
                'role' => $msg['role'] === 'user' ? 'user' : 'model',
                'parts' => $parts !== [] ? $parts : [['text' => '']],
            ];
        }

        $payload = [
            'contents' => $contents,
            'generationConfig' => [
                'temperature' => (float) ($options['temperature'] ?? 0.7),
                'maxOutputTokens' => (int) ($options['max_tokens'] ?? 8192),
            ],
        ];

        if ($systemInstruction) {
            $payload['systemInstruction'] = $systemInstruction;
        }

        $baseEndpoint = !empty($options['api_endpoint']) ? rtrim($options['api_endpoint'], '/') : rtrim(config('rudimah.ai.gemini_endpoint', 'https://generativelanguage.googleapis.com'), '/');
        $endpoint = "{$baseEndpoint}/v1beta/models/{$model}:generateContent";

        try {
            // Kunci lewat header; query string bocor ke log akses/exception.
            $response = Http::withHeaders(['x-goog-api-key' => $apiKey])
                ->withoutRedirecting()
                ->timeout(45)
                ->post($endpoint, $payload);
        } catch (\Throwable $e) {
            Log::error('Gemini API exception', ['error' => $e->getMessage()]);
            throw new \RuntimeException('Gagal menghubungi Google Gemini API: ' . $e->getMessage());
        }

        if ($response->successful()) {
            $data = $response->json();
            $text = $data['candidates'][0]['content']['parts'][0]['text'] ?? '';
            $tokens = $data['usageMetadata']['totalTokenCount'] ?? 0;

            if (empty(trim($text))) {
                throw new \RuntimeException("Model Google Gemini ({$model}) mengembalikan respon kosong.");
            }

            return [
                'content' => $text,
                'model' => $model,
                'tokens_used' => (int) $tokens,
                'metadata' => [
                    'provider' => 'gemini',
                    'finish_reason' => $data['candidates'][0]['finishReason'] ?? 'STOP',
                ],
            ];
        }

        $status = $response->status();
        $errBody = mb_strimwidth($response->body(), 0, 300, '...');
        Log::warning('Gemini API call returned non-200', ['status' => $status, 'body' => $errBody]);

        throw new \RuntimeException("Permintaan ke Google Gemini gagal (HTTP {$status}): {$errBody}");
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
        $model = $options['model'] ?? $this->defaultModel;

        $apiKey = !empty($this->apiKey) ? $this->apiKey : (string) config('rudimah.ai.gemini_key', '');

        if (empty($apiKey)) {
            throw new \RuntimeException('Kunci API Google Gemini belum dikonfigurasi di Pusat Konfigurasi AI Platform.');
        }

        $systemPrompt = "Ekstrak struk belanja/kuitansi ini ke dalam format JSON murni tanpa markdown wrapper. Satuan Rupiah integer tanpa sen.
Format JSON wajib:
{
  \"merchant_name\": \"string\",
  \"receipt_number\": \"string\",
  \"transaction_date\": \"YYYY-MM-DD\",
  \"currency\": \"Rp\",
  \"subtotal_minor\": 0,
  \"tax_minor\": 0,
  \"service_charge_minor\": 0,
  \"discount_minor\": 0,
  \"total_minor\": 0,
  \"items\": [
    {
      \"item_name\": \"string\",
      \"quantity\": 1,
      \"price_minor\": 0,
      \"discount_minor\": 0,
      \"total_minor\": 0
    }
  ]
}";

        $baseEndpoint = !empty($options['api_endpoint']) ? rtrim($options['api_endpoint'], '/') : rtrim(config('rudimah.ai.gemini_endpoint', 'https://generativelanguage.googleapis.com'), '/');
        $endpoint = "{$baseEndpoint}/v1beta/models/{$model}:generateContent";

        try {
            $response = Http::withHeaders(['x-goog-api-key' => $apiKey])->withoutRedirecting()->timeout(80)->retry(2, 500, static fn ($error) =>
                $error instanceof \Illuminate\Http\Client\ConnectionException ||
                ($error instanceof \Illuminate\Http\Client\RequestException && in_array($error->response->status(), [429, 502, 503, 504])), throw: false)->post($endpoint, [
                'contents' => [
                    [
                        'role' => 'user',
                        'parts' => [
                            ['text' => $systemPrompt],
                            [
                                'inlineData' => [
                                    'mimeType' => $mimeType,
                                    'data' => $fileBase64,
                                ],
                            ],
                        ],
                    ],
                ],
                'generationConfig' => [
                    'responseMimeType' => 'application/json',
                    'temperature' => 0.1,
                ],
            ]);
        } catch (\Throwable $e) {
            Log::error('Gemini Vision exception', ['error' => $e->getMessage()]);
            if (str_contains(strtolower($e->getMessage()), 'timed out') || str_contains(strtolower($e->getMessage()), 'timeout') || str_contains(strtolower($e->getMessage()), '28')) {
                throw new \RuntimeException("Pemindaian struk melebihi batas waktu (80 detik). Model '{$model}' pada Google Gemini kemungkinan sedang mengalami antrian tinggi atau tidak mendukung vision.");
            }
            throw new \RuntimeException('Gagal menghubungi model Vision Google Gemini: ' . $e->getMessage());
        }

        if ($response->successful()) {
            $jsonText = (string) $response->json('candidates.0.content.parts.0.text', '');
            $cleanJson = preg_replace('/```(?:json)?\s*([\s\S]*?)\s*```/', '$1', trim($jsonText));
            $parsed = json_decode($cleanJson, true);
            if (is_array($parsed)) {
                return \App\Modules\Pekan\Services\ReceiptDataNormalizer::normalize($parsed);
            }
            throw new \RuntimeException('Respon Gemini Vision tidak menghasilkan struktur JSON kuitansi yang valid.');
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
            throw new \RuntimeException("Model AI '{$model}' tidak mendukung fitur vision / pemindaian gambar (pesan Google Gemini: {$errMsg}). Silakan pilih model yang mendukung vision di Administrasi Sistem.");
        }

        throw new \RuntimeException("Pemindaian OCR Google Gemini gagal (HTTP {$status}): {$errMsg}");
    }

}
