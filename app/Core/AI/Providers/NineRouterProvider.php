<?php

namespace App\Core\AI\Providers;

use App\Core\AI\Contracts\AiProviderInterface;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class NineRouterProvider implements AiProviderInterface
{
    protected string $apiKey;
    protected string $defaultModel;
    protected string $apiBaseUrl;

    public function __construct(?string $apiKey = null, ?string $defaultModel = null, ?string $apiBaseUrl = null)
    {
        $this->apiKey = $apiKey ?: (string) config('rudimah.ai.ninerouter_key', env('NINEROUTER_API_KEY', ''));
        $this->defaultModel = $defaultModel ?: config('rudimah.ai.ninerouter_model', 'gpt-4o-mini');
        $this->apiBaseUrl = rtrim($apiBaseUrl ?: config('rudimah.ai.ninerouter_endpoint', env('NINEROUTER_API_ENDPOINT', 'https://api.9router.com/v1')), '/');
    }

    public function getName(): string
    {
        return '9router';
    }

    public function chat(array $messages, array $options = []): array
    {
        $model = !empty($options['model']) ? $options['model'] : $this->defaultModel;
        $endpoint = !empty($options['api_endpoint']) ? rtrim($options['api_endpoint'], '/') : $this->apiBaseUrl;

        if (empty($endpoint)) {
            $endpoint = rtrim(config('rudimah.ai.ninerouter_endpoint', 'https://api.9router.com/v1'), '/');
        }

        $apiKey = !empty($this->apiKey) ? $this->apiKey : (string) config('rudimah.ai.ninerouter_key', '');

        if (empty($apiKey)) {
            throw new \RuntimeException('Token akses / API Key 9Router belum dikonfigurasi di Pusat Konfigurasi AI Platform.');
        }

        $formattedMessages = [];
        foreach ($messages as $msg) {
            $formattedMessages[] = [
                'role' => $msg['role'],
                'content' => self::formatContent($msg['content']),
            ];
        }

        $url = $this->buildChatCompletionsUrl($endpoint);

        $payload = [
            'model' => $model,
            'messages' => $formattedMessages,
            'temperature' => (float) ($options['temperature'] ?? 0.7),
            'max_tokens' => (int) ($options['max_tokens'] ?? 2048),
            'stream' => false,
        ];

        try {
            $response = Http::withToken($apiKey)
                ->withoutRedirecting()
                ->timeout(60)
                ->post($url, $payload);
        } catch (\Throwable $e) {
            Log::error('9Router API connection exception', ['endpoint' => $url, 'error' => $e->getMessage()]);
            throw new \RuntimeException("Gagal menghubungi endpoint 9Router ({$url}): " . $e->getMessage());
        }

        if ($response->successful()) {
            $data = $response->json();

            // 1. Cek jika API mengembalikan payload error dengan status HTTP 200
            if (!empty($data['error'])) {
                $errMsg = is_array($data['error'])
                    ? ($data['error']['message'] ?? json_encode($data['error']))
                    : (string) $data['error'];
                throw new \RuntimeException("Layanan 9Router melaporkan kesalahan: {$errMsg}");
            }

            $content = '';

            // 2. Format standar OpenAI choices[0].message.content
            if (isset($data['choices'][0]['message']['content'])) {
                $rawContent = $data['choices'][0]['message']['content'];
                if (is_array($rawContent)) {
                    $parts = [];
                    foreach ($rawContent as $part) {
                        if (is_string($part)) {
                            $parts[] = $part;
                        } elseif (is_array($part) && isset($part['text'])) {
                            $parts[] = $part['text'];
                        }
                    }
                    $content = implode("\n", $parts);
                } else {
                    $content = (string) $rawContent;
                }
            }

            // 3. Format reasoning_content (DeepSeek-R1 / QwQ / thinking model pada 9Router)
            if (empty(trim($content)) && !empty($data['choices'][0]['message']['reasoning_content'])) {
                $content = (string) $data['choices'][0]['message']['reasoning_content'];
            }

            // 4. Format reasoning alternatif
            if (empty(trim($content)) && !empty($data['choices'][0]['message']['reasoning'])) {
                $content = (string) $data['choices'][0]['message']['reasoning'];
            }

            // 5. Format choices text (completions model)
            if (empty(trim($content)) && !empty($data['choices'][0]['text'])) {
                $content = (string) $data['choices'][0]['text'];
            }

            // 6. Format delta content
            if (empty(trim($content)) && !empty($data['choices'][0]['delta']['content'])) {
                $content = (string) $data['choices'][0]['delta']['content'];
            }

            // 7. Format tool calls arguments
            if (empty(trim($content)) && !empty($data['choices'][0]['message']['tool_calls'][0]['function']['arguments'])) {
                $content = (string) $data['choices'][0]['message']['tool_calls'][0]['function']['arguments'];
            }

            // 8. Format refusal
            if (empty(trim($content)) && !empty($data['choices'][0]['message']['refusal'])) {
                $content = (string) $data['choices'][0]['message']['refusal'];
            }

            // 9. Format response streaming SSE mentah jika endpoint mengembalikan chunk text
            if (empty(trim($content))) {
                $rawBody = $response->body();
                if (str_contains($rawBody, 'data:')) {
                    $lines = explode("\n", $rawBody);
                    $streamText = '';
                    foreach ($lines as $line) {
                        $line = trim($line);
                        if (str_starts_with($line, 'data:') && !str_contains($line, '[DONE]')) {
                            $chunkJson = json_decode(trim(substr($line, 5)), true);
                            if (!empty($chunkJson['choices'][0]['delta']['content'])) {
                                $streamText .= $chunkJson['choices'][0]['delta']['content'];
                            } elseif (!empty($chunkJson['choices'][0]['delta']['reasoning_content'])) {
                                $streamText .= $chunkJson['choices'][0]['delta']['reasoning_content'];
                            } elseif (!empty($chunkJson['choices'][0]['message']['content'])) {
                                $streamText .= $chunkJson['choices'][0]['message']['content'];
                            }
                        }
                    }
                    if (!empty(trim($streamText))) {
                        $content = $streamText;
                    }
                }
            }

            $tokens = (int) ($data['usage']['total_tokens'] ?? 0);

            if (empty(trim($content))) {
                $finishReason = $data['choices'][0]['finish_reason'] ?? 'tidak diketahui';
                $preview = mb_strimwidth($response->body(), 0, 300, '...');
                Log::warning('9Router empty response body', [
                    'endpoint' => $url,
                    'finish_reason' => $finishReason,
                    'body' => $preview,
                ]);
                throw new \RuntimeException("Model 9Router ({$model}) mengembalikan respon kosong (alasan berhenti: {$finishReason}). Respons mentah: {$preview}");
            }

            return [
                'content' => $content,
                'model' => $model,
                'tokens_used' => $tokens,
                'metadata' => [
                    'provider' => '9router',
                    'endpoint' => $endpoint,
                    'finish_reason' => $data['choices'][0]['finish_reason'] ?? 'stop',
                ],
            ];
        }

        $status = $response->status();
        $errBody = mb_strimwidth($response->body(), 0, 300, '...');
        Log::warning('9Router API returned non-200', [
            'status' => $status,
            'endpoint' => $url,
            'body' => $errBody,
        ]);

        throw new \RuntimeException("Permintaan ke 9Router ({$url}) gagal (HTTP {$status}): {$errBody}");
    }

    /**
     * Terima konten teks biasa maupun bagian multimodal (OpenAI image_url).
     */
    protected static function formatContent(mixed $content): mixed
    {
        if (!is_array($content)) {
            return $content;
        }

        $parts = [];
        foreach ($content as $part) {
            if (!is_array($part) || !isset($part['type'])) {
                continue;
            }
            if ($part['type'] === 'text') {
                $parts[] = ['type' => 'text', 'text' => (string) ($part['text'] ?? '')];
            } elseif ($part['type'] === 'image_url') {
                $url = $part['image_url']['url'] ?? ($part['image_url'] ?? null);
                if (is_string($url) && $url !== '') {
                    $parts[] = ['type' => 'image_url', 'image_url' => ['url' => $url]];
                }
            }
        }

        return $parts !== [] ? $parts : '';
    }

    public function extractReceipt(string $fileBase64, string $mimeType, array $options = []): array
    {
        // Gunakan persis model yang dipilih/dikonfigurasi pada Administrasi Sistem atau Ruang Kerja
        $model = !empty($options['model']) ? $options['model'] : $this->defaultModel;
        if (empty($model)) {
            $model = (string) config('rudimah.ai.ninerouter_model', 'high-models-agent');
        }

        $endpoint = !empty($options['api_endpoint']) ? rtrim($options['api_endpoint'], '/') : $this->apiBaseUrl;

        if (empty($endpoint)) {
            $endpoint = rtrim(config('rudimah.ai.ninerouter_endpoint', 'https://api.9router.com/v1'), '/');
        }

        $apiKey = !empty($this->apiKey) ? $this->apiKey : (string) config('rudimah.ai.ninerouter_key', '');

        if (empty($apiKey)) {
            throw new \RuntimeException('Token akses 9Router belum dikonfigurasi di Pusat Konfigurasi AI Platform.');
        }

        $url = $this->buildChatCompletionsUrl($endpoint);
        $prompt = 'Ekstrak data kuitansi atau struk belanja berikut ke dalam format JSON murni tanpa markdown wrapper. Format wajib:
{
  "merchant_name": "Nama Toko / Tempat Belanja",
  "receipt_number": "Nomor Struk / Kuitansi",
  "transaction_date": "YYYY-MM-DD",
  "currency": "Rp",
  "subtotal_minor": 0,
  "tax_minor": 0,
  "service_charge_minor": 0,
  "discount_minor": 0,
  "total_minor": 0,
  "items": [
    {
      "item_name": "Nama Barang / Jasa",
      "quantity": 1,
      "price_minor": 0,
      "discount_minor": 0,
      "total_minor": 0
    }
  ]
}
Catatan: Semua nilai nominal berupa integer dalam satuan Rupiah (tanpa sen). Kembalikan HANYA format JSON valid di atas tanpa teks pengantar, tanpa pemikiran/reasoning, dan tanpa markdown wrapper.';

        $normalizedMime = strtolower(trim($mimeType));
        if ($normalizedMime === 'image/jpg' || $normalizedMime === 'image/pjpeg') {
            $normalizedMime = 'image/jpeg';
        }

        $prompt .= \App\Modules\Pekan\Services\ReceiptDataNormalizer::instructions();
        $dataUrl = "data:{$normalizedMime};base64,{$fileBase64}";

        $finishReason = 'tidak diketahui';
        $preview = '';
        $response = null;

        // Dua percobaan: gateway kadang membalas teks bebas walau diminta JSON ketat, dan model
        // reasoning kadang memotong JSON di tengah pada percobaan pertama.
        for ($attempt = 1; $attempt <= 2; $attempt++) {
            $attemptPrompt = $attempt === 1
                ? $prompt
                : $prompt . "\n\nBalasan sebelumnya tidak dapat dibaca sebagai JSON. Ulangi dan kembalikan HANYA objek JSON valid sesuai skema, tanpa markdown, tanpa reasoning, dan tanpa teks pengantar.";

            try {
                $response = Http::withToken($apiKey)
                    ->withoutRedirecting()
                    ->timeout(80)
                    ->retry(2, 1000, static fn ($error) =>
                        $error instanceof \Illuminate\Http\Client\ConnectionException ||
                        ($error instanceof \Illuminate\Http\Client\RequestException && in_array($error->response->status(), [429, 502, 503, 504])), throw: false)
                    ->post($url, [
                        'model' => $model,
                        'messages' => [
                            [
                                'role' => 'user',
                                'content' => [
                                    ['type' => 'text', 'text' => $attemptPrompt],
                                    [
                                        'type' => 'image_url',
                                        'image_url' => ['url' => $dataUrl],
                                    ],
                                ],
                            ],
                        ],
                        'temperature' => 0.1,
                        'max_tokens' => $attempt === 1 ? 4096 : 8192,
                        'stream' => false,
                    ]);
            } catch (\Throwable $e) {
                Log::error('9Router OCR API connection exception', ['model' => $model, 'attempt' => $attempt, 'error' => $e->getMessage()]);
                if (str_contains(strtolower($e->getMessage()), 'timed out') || str_contains(strtolower($e->getMessage()), 'timeout') || str_contains(strtolower($e->getMessage()), '28')) {
                    throw new \RuntimeException("Pemindaian struk melebihi batas waktu (80 detik). Model '{$model}' di 9Router kemungkinan tidak mendukung vision atau gateway sedang mengalami antrian/latensi tinggi. Silakan pilih model vision (seperti gpt-4o-mini atau gemini-1.5-flash) di Administrasi Sistem.");
                }
                throw new \RuntimeException("Gagal menghubungi layanan OCR 9Router ({$url}): " . $e->getMessage());
            }

            if (!$response->successful()) {
                break;
            }

            $data = $response->json() ?: [];

            // Cek jika API mengembalikan payload error dengan HTTP 200
            if (!empty($data['error'])) {
                $errMsg = is_array($data['error'])
                    ? ($data['error']['message'] ?? json_encode($data['error']))
                    : (string) $data['error'];

                if (
                    str_contains(strtolower($errMsg), 'no active credentials for provider') ||
                    str_contains(strtolower($errMsg), 'not support') ||
                    str_contains(strtolower($errMsg), 'unsupported') ||
                    str_contains(strtolower($errMsg), 'vision') ||
                    str_contains(strtolower($errMsg), 'image')
                ) {
                    throw new \RuntimeException("Model AI '{$model}' tidak mendukung fitur vision / pemindaian gambar (pesan 9Router: {$errMsg}). Silakan pilih model yang mendukung vision di Administrasi Sistem.");
                }

                throw new \RuntimeException("Layanan 9Router melaporkan kesalahan: {$errMsg}");
            }

            $rawText = $this->extractChatText($data, $response->body());
            $finishReason = (string) ($data['choices'][0]['finish_reason'] ?? 'tidak diketahui');

            $parsed = $this->parseReceiptJson($rawText);
            if ($parsed !== null) {
                return \App\Modules\Pekan\Services\ReceiptDataNormalizer::normalize($parsed);
            }

            $preview = mb_strimwidth(trim($rawText) !== '' ? trim($rawText) : $response->body(), 0, 300, '...');
            Log::warning('9Router OCR returned unparsable JSON', [
                'model' => $model,
                'attempt' => $attempt,
                'finish_reason' => $finishReason,
                'preview' => $preview,
            ]);

            // Percobaan ulang hanya berguna bila JSON terpotong; selain itu masalahnya pada
            // keterbacaan gambar dan ditangani oleh variasi orientasi di ReceiptOcrService.
            if ($finishReason !== 'length') {
                break;
            }
        }

        if ($response !== null && !$response->successful()) {
            $status = $response->status();
            $errData = $response->json();
            $errMsg = $errData['error']['message'] ?? $errData['message'] ?? mb_strimwidth($response->body(), 0, 300, '...');

            // Deteksi jelas jika model yang dipilih tidak mendukung vision atau kredensialnya tidak aktif di 9Router
            if (
                str_contains(strtolower($errMsg), 'no active credentials for provider') ||
                str_contains(strtolower($errMsg), 'not support') ||
                str_contains(strtolower($errMsg), 'unsupported') ||
                str_contains(strtolower($errMsg), 'vision') ||
                str_contains(strtolower($errMsg), 'image')
            ) {
                throw new \RuntimeException("Model AI '{$model}' tidak mendukung fitur vision / pemindaian gambar (pesan 9Router: {$errMsg}). Silakan pilih model yang mendukung vision di Administrasi Sistem.");
            }

            throw new \RuntimeException("Pemindaian OCR 9Router gagal (HTTP {$status}): {$errMsg}");
        }

        throw new \RuntimeException("Respon model OCR 9Router tidak berisi JSON kuitansi yang valid (alasan berhenti: {$finishReason}). Cuplikan balasan: {$preview}");
    }

    /**
     * Ambil teks balasan dari semua bentuk payload chat completion yang lazim dipakai gateway.
     */
    protected function extractChatText(array $data, string $rawBody): string
    {
        $rawText = '';

        if (isset($data['choices'][0]['message']['content'])) {
            $rawContent = $data['choices'][0]['message']['content'];
            if (is_array($rawContent)) {
                $parts = [];
                foreach ($rawContent as $part) {
                    if (is_string($part)) {
                        $parts[] = $part;
                    } elseif (is_array($part) && isset($part['text'])) {
                        $parts[] = $part['text'];
                    }
                }
                $rawText = implode("\n", $parts);
            } else {
                $rawText = (string) $rawContent;
            }
        }

        if (empty(trim($rawText)) && !empty($data['choices'][0]['message']['reasoning_content'])) {
            $rawText = (string) $data['choices'][0]['message']['reasoning_content'];
        }

        if (empty(trim($rawText)) && !empty($data['choices'][0]['message']['reasoning'])) {
            $rawText = (string) $data['choices'][0]['message']['reasoning'];
        }

        if (empty(trim($rawText)) && !empty($data['choices'][0]['text'])) {
            $rawText = (string) $data['choices'][0]['text'];
        }

        if (empty(trim($rawText)) && !empty($data['choices'][0]['delta']['content'])) {
            $rawText = (string) $data['choices'][0]['delta']['content'];
        }

        if (empty(trim($rawText)) && !empty($data['choices'][0]['message']['tool_calls'][0]['function']['arguments'])) {
            $rawText = (string) $data['choices'][0]['message']['tool_calls'][0]['function']['arguments'];
        }

        if (empty(trim($rawText)) && !empty($data['choices'][0]['message']['refusal'])) {
            $rawText = (string) $data['choices'][0]['message']['refusal'];
        }

        // Fallback SSE mentah: sebagian gateway membalas event stream walau stream=false.
        if (empty(trim($rawText)) && str_contains($rawBody, 'data:')) {
            $streamText = '';
            foreach (explode("\n", $rawBody) as $line) {
                $line = trim($line);
                if (!str_starts_with($line, 'data:') || str_contains($line, '[DONE]')) {
                    continue;
                }
                $chunk = json_decode(trim(substr($line, 5)), true);
                if (!is_array($chunk)) {
                    continue;
                }
                if (!empty($chunk['error'])) {
                    // Simpan pesan error agar bisa dilaporkan sebagai kegagalan, bukan JSON tidak valid.
                    $error = is_array($chunk['error'])
                        ? ($chunk['error']['message'] ?? json_encode($chunk['error']))
                        : (string) $chunk['error'];
                    throw new \RuntimeException("Layanan 9Router melaporkan kesalahan: {$error}");
                }
                $streamText .= (string) ($chunk['choices'][0]['delta']['content']
                    ?? $chunk['choices'][0]['delta']['reasoning_content']
                    ?? $chunk['choices'][0]['message']['content']
                    ?? '');
            }
            $rawText = $streamText;
        }

        return $rawText;
    }

    /**
     * Ambil objek JSON pertama yang seimbang; toleran terhadap markdown, tag <think>, dan teks pengantar.
     */
    protected function parseReceiptJson(string $rawText): ?array
    {
        $text = (string) preg_replace('/```(?:json)?\s*([\s\S]*?)\s*```/', '$1', trim($rawText));
        $text = (string) preg_replace('/<think>[\s\S]*?<\/think>/i', '', $text);

        $offset = 0;
        while (($start = strpos($text, '{', $offset)) !== false) {
            $depth = 0;
            $inString = false;
            $escaped = false;
            $end = null;

            for ($i = $start, $length = strlen($text); $i < $length; $i++) {
                $char = $text[$i];
                if ($inString) {
                    if ($escaped) {
                        $escaped = false;
                    } elseif ($char === '\\') {
                        $escaped = true;
                    } elseif ($char === '"') {
                        $inString = false;
                    }
                    continue;
                }

                if ($char === '"') {
                    $inString = true;
                } elseif ($char === '{') {
                    $depth++;
                } elseif ($char === '}') {
                    $depth--;
                    if ($depth === 0) {
                        $end = $i;
                        break;
                    }
                }
            }

            if ($end !== null) {
                $candidate = substr($text, $start, $end - $start + 1);
                $parsed = json_decode($candidate, true);
                if (!is_array($parsed)) {
                    // Model kadang menyisakan koma sebelum penutup; perbaiki sekali sebelum menyerah.
                    $parsed = json_decode((string) preg_replace('/,\s*([}\]])/', '$1', $candidate), true);
                }
                if (is_array($parsed) && $parsed !== []) {
                    return $parsed;
                }
            }

            $offset = $start + 1;
        }

        return null;
    }

    protected function buildChatCompletionsUrl(string $endpoint): string
    {
        $clean = rtrim($endpoint, '/');
        if (empty($clean)) {
            $clean = rtrim(config('rudimah.ai.ninerouter_endpoint', 'https://api.9router.com/v1'), '/');
        }
        if (str_ends_with($clean, '/chat/completions')) {
            return $clean;
        }
        if (str_ends_with($clean, '/v1')) {
            return "{$clean}/chat/completions";
        }
        return "{$clean}/v1/chat/completions";
    }
}
