<?php

namespace App\Core\AI\Services;

use App\Core\AI\AiProviderManager;
use App\Core\AI\Models\AiConversation;
use App\Core\AI\Models\AiMessage;
use App\Core\AI\Models\TenantAiSetting;
use App\Core\Audit\AuditLogger;
use App\Core\Tenancy\TenantContext;
use App\Modules\Pekan\Models\FinanceTransaction;
use App\Modules\Pekan\Models\FinanceReminder;
use App\Modules\Pekan\Models\FinanceCategory;
use App\Modules\Pekan\Models\FinanceSavings;
use App\Modules\Pekan\Services\ReceiptOcrService;
use App\Modules\Pekan\Services\TransactionService;
use App\Shared\Helpers\MoneyHelper;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;


class TenantAssistantService
{
    use Assistant\HandlesTransactions;
    use Assistant\ParsesNominal;
    use Assistant\BuildsCharts;
    use Assistant\HandlesReminders;
    use Assistant\HandlesSavings;

    protected AiProviderManager $providerManager;
    protected TenantFinancialContextBuilder $contextBuilder;
    protected TransactionService $transactionService;

    public function __construct(
        AiProviderManager $providerManager,
        TenantFinancialContextBuilder $contextBuilder,
        TransactionService $transactionService
    ) {
        $this->providerManager = $providerManager;
        $this->contextBuilder = $contextBuilder;
        $this->transactionService = $transactionService;
    }

    /**
     * Memulai percakapan baru untuk tenant dan user aktif.
     */
    public function startConversation(string $title = 'Percakapan Baru'): AiConversation
    {
        $tenantId = TenantContext::id();
        $userId = auth()->id();

        if (!$tenantId || !$userId) {
            throw new \RuntimeException('Konteks ruang dan pengguna wajib aktif.');
        }

        PlatformAiService::applyRuntimeConfig();
        $platformSettings = PlatformAiService::getSettings();
        $activePlatformProvider = $platformSettings['active_provider'] ?? config('rudimah.ai.default_provider', 'gemini');
        $activeProviderDetails = $platformSettings['providers'][$activePlatformProvider] ?? [];

        $setting = TenantAiSetting::where('tenant_id', $tenantId)->first();
        $hasCustomKey = !empty($setting?->api_key_encrypted) && !empty($setting?->api_key);
        $isUsingCustom = $hasCustomKey && !empty($setting?->provider);

        // Otomatis mewarisi dari Administrasi Sistem jika ruang kerja tidak menggunakan kunci kustom
        $activeProvider = $isUsingCustom ? $setting->provider : $activePlatformProvider;
        $normalizedProvider = (strtolower($activeProvider) === 'ninerouter') ? '9router' : strtolower($activeProvider);
        $activeDetails = $isUsingCustom ? [] : ($platformSettings['providers'][$normalizedProvider] ?? []);

        $activeModel = $isUsingCustom
            ? ($setting->model ?: ($activeDetails['model'] ?? ''))
            : ($activeDetails['model'] ?? config("rudimah.ai.{$normalizedProvider}_model", ''));

        $conversation = AiConversation::create([
            'id' => (string) Str::uuid(),
            'tenant_id' => $tenantId,
            'user_id' => $userId,
            'title' => $title,
            'provider' => $activeProvider,
            'model' => $activeModel,
        ]);

        AuditLogger::log('ai_conversation_created', 'ai_conversations', $conversation->id, null, [
            'provider' => $activeProvider,
            'model' => $activeModel,
        ]);

        return $conversation;
    }

    /**
     * Mengirim pesan ke AI Assistant dan mendapatkan respon dalam isolasi tenant.
     *
     * @param array{url: string, mime: string, base64: string}|null $image Lampiran gambar untuk percakapan multimodal.
     */
    public function sendMessage(AiConversation $conversation, string $userMessageText, ?array $image = null): AiMessage
    {
        // Lindungi proses eksekusi dari pemutusan koneksi klien (tab ditutup, refresh, atau berpindah tab)
        // agar seluruh operasi database dan AI tetap berjalan tuntas hingga selesai
        ignore_user_abort(true);
        if (!ini_get('safe_mode')) {
            @set_time_limit(180);
        }

        $tenantId = TenantContext::id();
        $userId = auth()->id();

        // Verifikasi isolasi keamanan: percakapan wajib milik tenant dan user yang sedang aktif
        if ($conversation->tenant_id !== $tenantId) {
            throw new \Illuminate\Auth\Access\AuthorizationException('Percakapan ini berada di luar ruang Anda.');
        }

        if ($conversation->user_id !== $userId && !auth()->user()?->is_super_admin) {
            throw new \Illuminate\Auth\Access\AuthorizationException('Anda tidak memiliki akses ke percakapan ini.');
        }

        // Terapkan konfigurasi AI platform runtime sebelum pemrosesan
        PlatformAiService::applyRuntimeConfig();

        if ($image !== null && trim($userMessageText) === '') {
            $userMessageText = 'Tolong jelaskan isi gambar yang saya lampirkan.';
        }

        // 1. Simpan pesan pengguna
        $userMessage = AiMessage::create([
            'id' => (string) Str::uuid(),
            'conversation_id' => $conversation->id,
            'tenant_id' => $tenantId,
            'role' => 'user',
            'content' => $userMessageText,
            'metadata' => $image !== null ? ['attachment' => ['url' => $image['url'], 'mime' => $image['mime']]] : null,
        ]);

        // Lampiran pesan ini ikut dilampirkan bila model mencatat transaksi dari pesan yang sama.
        $messageAttachmentImages = ($image !== null && !empty($image['url']))
            ? [[
                'name' => basename((string) $image['url']),
                'url' => $image['url'],
                'size' => 0,
                'created_at' => now()->toIso8601String(),
            ]]
            : null;

        // Perbarui judul percakapan bila masih default
        if ($conversation->title === 'Percakapan Baru') {
            $conversation->update([
                'title' => mb_strimwidth($userMessageText, 0, 40, '...'),
            ]);
        }

        // 2. Evaluasi Perlindungan Keamanan & Anti-Injeksi Prompt Cepat
        if ($this->isExplicitOutOfScopeOrInjection($userMessageText)) {
            $refusalText = "Maaf, sebagai Asisten Cerdas RUDIMAH, peran saya dikhususkan untuk membantu manajemen keuangan harian (PEKAN), pencatatan transaksi, pos anggaran, target tabungan, pengingat tagihan, dan visualisasi grafik keuangan pada ruang ini. Saya tidak dapat melayani permintaan penulisan kode program/skrip atau topik di luar manajemen keuangan platform RUDIMAH.";

            return AiMessage::create([
                'id' => (string) Str::uuid(),
                'conversation_id' => $conversation->id,
                'tenant_id' => $tenantId,
                'role' => 'assistant',
                'content' => $refusalText,
                'metadata' => [
                    'guarded' => true,
                    'reason' => 'prompt_injection_or_out_of_scope',
                ],
            ]);
        }

        // 3. Ambil konfigurasi AI Ruang Kerja atau Platform Global
        $setting = TenantAiSetting::where('tenant_id', $tenantId)->first();
        if ($setting && !$setting->is_enabled) {
            return AiMessage::create([
                'id' => (string) Str::uuid(),
                'conversation_id' => $conversation->id,
                'tenant_id' => $tenantId,
                'role' => 'assistant',
                'content' => 'Layanan Asisten AI saat ini sedang dinonaktifkan oleh administrator ruang Anda.',
                'metadata' => ['disabled' => true],
            ]);
        }

        // Tentukan provider, model, dan endpoint aktif (otomatis warisi dari Administrasi Sistem bila tidak ada kunci kustom)
        $platformSettings = PlatformAiService::getSettings();
        $activePlatformProvider = $platformSettings['active_provider'] ?? config('rudimah.ai.default_provider', 'gemini');
        $activeProviderDetails = $platformSettings['providers'][$activePlatformProvider] ?? [];

        $hasCustomKey = !empty($setting?->api_key_encrypted) && !empty($setting?->api_key);
        $isUsingCustom = $hasCustomKey && !empty($setting?->provider);

        $activeProvider = $isUsingCustom ? $setting->provider : $activePlatformProvider;
        $normalizedProvider = (strtolower($activeProvider) === 'ninerouter') ? '9router' : strtolower($activeProvider);
        $activeDetails = $isUsingCustom ? [] : ($platformSettings['providers'][$normalizedProvider] ?? []);

        $activeModel = $isUsingCustom
            ? ($setting->model ?: ($activeDetails['model'] ?? ''))
            : ($activeDetails['model'] ?? config("rudimah.ai.{$normalizedProvider}_model", ''));

        $activeEndpoint = $isUsingCustom && !empty($setting?->api_endpoint)
            ? $setting->api_endpoint
            : ($activeDetails['api_endpoint'] ?? config("rudimah.ai.{$normalizedProvider}_endpoint"));

        // Jika percakapan lama memiliki provider atau model yang berbeda dari konfigurasi aktif, sinkronkan ke konfigurasi aktif
        if ($conversation->provider !== $activeProvider || $conversation->model !== $activeModel) {
            $conversation->update([
                'provider' => $activeProvider,
                'model' => $activeModel,
            ]);
        }

        // 3. Bangun prompt sistem dengan batasan ketat tenant dan konteks data riil
        $systemPrompt = $this->contextBuilder->buildSystemPrompt($setting?->system_instructions, $userMessageText);

        // 4. Siapkan riwayat percakapan (maksimal 10 pesan terakhir)
        $pastMessages = AiMessage::where('conversation_id', $conversation->id)
            ->where('tenant_id', $tenantId)
            ->orderBy('created_at', 'desc')
            // Timestamp berpresisi detik: buat urutan tetap sehingga balasan asisten selalu
            // dibaca setelah pertanyaan pengguna pada detik yang sama.
            ->orderByRaw("CASE WHEN role = 'assistant' THEN 0 ELSE 1 END")
            ->orderByDesc('id')
            ->limit(10)
            ->get()
            ->reverse();

        $messagesPayload = [
            ['role' => 'system', 'content' => $systemPrompt],
        ];

        foreach ($pastMessages as $pm) {
            $content = $pm->content;

            // Multimodal hanya untuk pesan terkini agar riwayat tidak mengirim ulang gambar besar.
            if ($image !== null && $pm->id === $userMessage->id) {
                $content = [
                    ['type' => 'text', 'text' => $pm->content],
                    ['type' => 'image_url', 'image_url' => ['url' => "data:{$image['mime']};base64,{$image['base64']}"]],
                ];
            }

            if ($pm->role === 'assistant') {
                // Bersihkan info sistem teknis internal yang mungkin pernah tersimpan di pesan asisten sebelumnya
                $content = preg_replace('/\[(?:Info Sistem|System Info):\s*(?:Mutasi yang diproses|Processed transactions?).*?\]/is', '', $content);
                $content = trim($content);
            }

            $messagesPayload[] = [
                'role' => $pm->role,
                'content' => $content,
            ];

            // Masukkan informasi mutasi yang berhasil diproses sebelumnya sebagai pesan peran 'system' (bukan ucapan asisten)
            if ($pm->role === 'assistant' && !empty($pm->metadata['recorded_transactions'])) {
                $txList = $pm->metadata['recorded_transactions'];
                $summaryList = [];
                foreach ($txList as $t) {
                    $desc = $t['description'] ?? 'Transaksi';
                    $id = $t['id'] ?? '';
                    $date = $t['date'] ?? '';
                    $merchant = !empty($t['merchant_name']) ? " di {$t['merchant_name']}" : '';
                    $amt = MoneyHelper::formatIdr((int) ($t['amount_minor'] ?? 0));
                    $act = $t['action'] ?? 'dicatat';
                    $summaryList[] = "ID: {$id} ({$desc}{$merchant}, {$amt}, {$date}, status: {$act})";
                }
                $messagesPayload[] = [
                    'role' => 'system',
                    'content' => "[Konteks Sistem: Transaksi yang baru dicatat/diubah pada sesi ini: " . implode('; ', $summaryList) . "]",
                ];
            }
        }

        // 5. Panggil provider AI yang sesuai
        $provider = $this->providerManager->resolve($activeProvider, $setting);
        $options = [
            'model' => $activeModel,
            'temperature' => $setting?->temperature ?? 0.7,
            'api_endpoint' => $activeEndpoint,
            'max_tokens' => (int) config('rudimah.ai.max_output_tokens', 8192),
        ];

        try {
            $response = $provider->chat($messagesPayload, $options);
            $replyContent = $response['content'] ?? '';
            $tokensUsed = (int) ($response['tokens_used'] ?? 0);
            $meta = array_merge($response['metadata'] ?? [], [
                'provider' => $provider->getName(),
                'model' => $response['model'] ?? $activeModel,
                'tokens_used' => $tokensUsed,
                'tenant_verified' => $tenantId,
            ]);
        } catch (\Throwable $e) {
            Log::error("[TenantAssistantService] Gagal memproses respon AI ({$activeProvider}): " . $e->getMessage());
            $replyContent = "Terjadi kendala saat menghubungi layanan AI. Silakan coba lagi beberapa saat.";
            $tokensUsed = 0;
            $meta = [
                'error' => true,
                'provider' => $activeProvider,
                'model' => $activeModel,
            ];
        }

        // Jika terjadi error pada provider AI (misal timeout atau gangguan gateway),
        // cek apakah pengguna mengirim instruksi transaksi/koreksi langsung.
        // Jika ya, selesaikan mutasi secara lokal agar pengguna tidak terganggu kegagalan gateway eksternal.
        $parsedActions = [];
        $cleanedReply = $replyContent;
        if (!empty($meta['error'])) {
            [$fallbackActions, $fallbackCleaned] = $this->extractTransactionActions('', $userMessageText, $conversation->id, $tenantId);
            if (!empty($fallbackActions)) {
                $parsedActions = $fallbackActions;
                $cleanedReply = '';
                unset($meta['error'], $meta['error_detail']);
            }
        }

        if (empty(trim($replyContent))) {
            $replyContent = "Maaf, asisten tidak menghasilkan respon yang dapat ditampilkan. Silakan coba ajukan pertanyaan kembali.";
        }

        // 6. Deteksi dan Eksekusi Tindakan Transaksi (Pencatatan, Pengubahan/Ralat, dan Penghapusan)
        $recordedTransactions = [];
        if (empty($parsedActions)) {
            [$parsedActions, $cleanedReply] = $this->extractTransactionActions($replyContent, $userMessageText, $conversation->id, $tenantId);
        }

        $userMessageTrimmed = trim($userMessageText);
        $isCorrectionIntent = (bool) preg_match('/\b(salah|rubah|ubah|ralat|koreksi|ganti|edit|revisi|bukan\b.*?\btapi|ko\s+tanggal|kok\s+tanggal|masih\s+tanggal)\b/i', $userMessageTrimmed);
        $isDeleteIntent = (bool) preg_match('/\b(hapus|batalkan|delete)\s+(transaksi|mutasi|catatan)\b/i', $userMessageTrimmed);
        $isExplicitCreate = (bool) preg_match('/\b(catat|catet|nyatet|tambah|masuk(?:in|kan)?|simpan|input|buatkan\s+(?:transaksi|mutasi|catatan|pengeluaran|pemasukan)|tadi\s+(?:makan|beli|minum|jajan|belanja)|beli|makan|bayar)\b/i', $userMessageTrimmed);

        // Peran viewer bersifat baca-saja di seluruh kanal (termasuk chat WhatsApp/Telegram).
        $viewerBlocked = TenantContext::get()?->role === 'viewer' && !auth()->user()?->is_super_admin;
        if ($viewerBlocked) {
            $parsedActions = [];
        }

        $detectedUnitPriceInfo = null;
        if (!empty($parsedActions)) {
            foreach ($parsedActions as $action) {
                try {
                    $rawAction = strtolower($action['action'] ?? '');
                    if ($isDeleteIntent) {
                        $actionType = 'delete';
                    } elseif ($isCorrectionIntent && !$isExplicitCreate) {
                        $actionType = 'update';
                    } elseif ($isExplicitCreate && !$isCorrectionIntent) {
                        // Pengguna secara eksplisit meminta pencatatan baru, abaikan halusinasi 'update' dari AI
                        $actionType = 'create';
                    } elseif (!empty($rawAction)) {
                        $actionType = $rawAction;
                    } else {
                        $actionType = 'create';
                    }

                    $amountMinor = (int) ($action['amount_minor'] ?? 0);
                    if ($amountMinor <= 0 && !empty($action['amount'])) {
                        $amountMinor = (int) round((float) $action['amount']);
                    }

                    // Resolusi Nama Merchant / Tempat
                    $merchantName = $action['merchant_name'] ?? $action['merchant'] ?? $action['toko'] ?? $action['tempat'] ?? $action['store'] ?? null;
                    if (empty($merchantName)) {
                        $searchSource = ($action['description'] ?? '') . ' ' . $userMessageTrimmed;
                        if (preg_match('/\bdi\s+([A-Za-z0-9\s]{2,35}?)(?:\s+(?:sebesar|seharga|senilai|\d|rp|\,|$|\.))/i', $searchSource, $mMatch)) {
                            $candidate = trim($mMatch[1]);
                            if (!preg_match('/^(hari|sini|situ|sana|atas|bawah|dalam|luar|kemarin|tadi)$/i', $candidate)) {
                                $merchantName = ucwords($candidate);
                            }
                        }
                    }

                    // Resolusi Merchant Otomatis untuk Bahan Bakar (BBM) jika belum terisi
                    if (empty($merchantName)) {
                        $fuelSource = strtolower(($action['description'] ?? '') . ' ' . $userMessageTrimmed);
                        if (preg_match('/\b(pertamax(?:\s*(?:turbo|green))?|pertalite|dexlite|biosolar|solar pertamina|pertamina dex)\b/i', $fuelSource)) {
                            $merchantName = 'SPBU Pertamina';
                        } elseif (preg_match('/\b(shell\s*(?:super|v-power|diesel)?)\b/i', $fuelSource)) {
                            $merchantName = 'Shell';
                        } elseif (preg_match('/\b(bp\s*(?:92|ultimate|diesel)?)\b/i', $fuelSource)) {
                            $merchantName = 'BP-AKR';
                        } elseif (preg_match('/\b(revvo|vivo)\b/i', $fuelSource)) {
                            $merchantName = 'SPBU Vivo';
                        } elseif (preg_match('/\b(bensin|bbm|spbu|pom bensin)\b/i', $fuelSource)) {
                            $merchantName = 'SPBU';
                        }
                    }

                    // Resolusi Deskripsi Ringkas & Catatan Tambahan Lengkap
                    $rawDescription = trim($action['description'] ?? '');
                    $rawNotes = trim($action['notes'] ?? '');

                    // Catatan Tambahan (notes): Simpan informasi lengkap dan detail
                    $fullDetailedNotes = $rawNotes;
                    if (empty($fullDetailedNotes) || in_array(strtolower($fullDetailedNotes), ['dicatat secara otomatis melalui asisten ai', 'transaksi'])) {
                        $fullDetailedNotes = $rawDescription;
                    }
                    if (empty($fullDetailedNotes) || in_array(strtolower($fullDetailedNotes), ['transaksi', 'makan', 'makan siang', 'makan malam', 'makan pagi', 'pengeluaran'])) {
                        $fullDetailedNotes = $userMessageTrimmed;
                    }
                    if (!empty($merchantName) && stripos($fullDetailedNotes, $merchantName) === false) {
                        $fullDetailedNotes .= ' di ' . $merchantName;
                    }

                    // Nama Transaksi (description): Cukup summary atau singkatan ringkas (contoh: "Sarapan", "Makan Siang", "Beli Bensin")
                    $description = $this->generateShortTransactionSummary($rawDescription, $userMessageTrimmed, $merchantName);

                    // Deteksi Harga Satuan dan Kuantitas/Volume (misal BBM per liter atau timbangan per kg)
                    $unitPriceInfo = $this->detectUnitPriceAndVolume($userMessageTrimmed, $amountMinor);
                    if ($unitPriceInfo) {
                        $detectedUnitPriceInfo = $unitPriceInfo;
                    }

                    // Ekstraksi / Pembentukan Baris Item Transaksi
                    $items = [];
                    $calculatedItemsTotal = 0;
                    if (!empty($action['items']) && is_array($action['items'])) {
                        foreach ($action['items'] as $item) {
                            $itemName = trim($item['item_name'] ?? $item['name'] ?? $item['deskripsi'] ?? '');
                            if (!empty($itemName)) {
                                $rawQty = $item['quantity'] ?? $item['qty'] ?? 1;
                                $itemQty = is_numeric($rawQty) ? (float) $rawQty : 1;
                                if ($itemQty <= 0) {
                                    $itemQty = 1;
                                }
                                $itemPrice = (int) ($item['price_minor'] ?? $item['price'] ?? 0);
                                if ($itemPrice <= 0 && $itemQty > 0 && count($action['items']) === 1) {
                                    $itemPrice = (int) round($amountMinor / $itemQty);
                                }
                                $itemTotal = (int) ($item['total_minor'] ?? round($itemPrice * $itemQty));
                                if ($itemTotal <= 0 && $itemPrice > 0) {
                                    $itemTotal = (int) round($itemPrice * $itemQty);
                                }

                                // Koreksi jika model AI hanya mengisi quantity: 1 dan price_minor sama dengan total belanja,
                                // padahal pengguna secara eksplisit menyebutkan harga satuan per unit/liter/kg
                                if (count($action['items']) === 1 && $unitPriceInfo && $unitPriceInfo['unit_price'] > 0) {
                                    if ($itemQty == 1 && ($itemPrice == $amountMinor || $itemPrice <= 0)) {
                                        $itemQty = $unitPriceInfo['quantity'];
                                        $itemPrice = $unitPriceInfo['unit_price'];
                                        $itemTotal = $amountMinor;
                                    }
                                }

                                $calculatedItemsTotal += $itemTotal;
                                $items[] = [
                                    'item_name' => $itemName,
                                    'quantity' => $itemQty,
                                    'price_minor' => $itemPrice,
                                    'total_minor' => $itemTotal,
                                    'discount_minor' => 0,
                                ];
                            }
                        }
                    }

                    // Sinkronisasi nominal transaksi jika model mengembalikan daftar item
                    if ($calculatedItemsTotal > 0 && ($amountMinor <= 0 || $amountMinor < $calculatedItemsTotal)) {
                        $amountMinor = $calculatedItemsTotal;
                    }
                    if (empty($items) && $amountMinor > 0) {
                        $cleanItemName = $description;
                        if ($merchantName) {
                            $cleanItemName = trim(preg_replace('/\s+di\s+' . preg_quote($merchantName, '/') . '/i', '', $cleanItemName));
                        }
                        if (preg_match('/(?:makan\s+(?:siang|pagi|malam)?\s*(?:makai|pakai|menu)?\s*)([A-Za-z0-9\s]{2,35}?)(?:\s+(?:sebesar|seharga|senilai|\d|rp|di\b|$))/i', $userMessageTrimmed, $imMatch)) {
                            $candidateItem = trim($imMatch[1]);
                            if (!empty($candidateItem)) {
                                $cleanItemName = ucwords($candidateItem);
                            }
                        }
                        if (preg_match('/(?:beli|isi)\s+(bensin\s+[a-z0-9]+|pertamax(?:\s*(?:turbo|green))?|pertalite|solar|dexlite)\b/i', $userMessageTrimmed, $fmMatch)) {
                            $cleanItemName = ucwords($fmMatch[1]);
                        }

                        $itemQty = 1;
                        $itemPrice = $amountMinor;
                        if ($unitPriceInfo && $unitPriceInfo['unit_price'] > 0) {
                            $itemQty = $unitPriceInfo['quantity'];
                            $itemPrice = $unitPriceInfo['unit_price'];
                        }

                        $items[] = [
                            'item_name' => $cleanItemName ?: 'Transaksi',
                            'quantity' => $itemQty,
                            'price_minor' => $itemPrice,
                            'total_minor' => $amountMinor,
                            'discount_minor' => 0,
                        ];
                    }

                    // A. AKSI PENGHAPUSAN TRANSAKSI
                    if ($actionType === 'delete') {
                        $targetTx = null;
                        $candidateTxId = ltrim(trim($action['transaction_id'] ?? ''), '#');
                        if (empty($candidateTxId) && preg_match('/#([a-f0-9]{6,36})\b/i', $userMessageTrimmed, $idm)) {
                            $candidateTxId = $idm[1];
                        }
                        if (!empty($candidateTxId)) {
                            $targetTx = FinanceTransaction::where('tenant_id', $tenantId)
                                ->where(function ($q) use ($candidateTxId) {
                                    $q->where('id', $candidateTxId)
                                      ->orWhere('id', 'like', $candidateTxId . '%');
                                })->first();
                        }
                        if (!$targetTx) {
                            $targetTx = $this->resolveLastRecordedTransaction($conversation->id, $tenantId, $description);
                        }
                        if ($targetTx) {
                            $deletedDesc = $targetTx->description;
                            $deletedMerchant = $targetTx->merchant_name;
                            $deletedAmount = $targetTx->amount_minor;
                            $deletedDate = $targetTx->transaction_date ? \Carbon\Carbon::parse($targetTx->transaction_date)->format('Y-m-d') : now()->toDateString();
                            $targetTx->delete();
                            $recordedTransactions[] = [
                                'id' => $targetTx->id,
                                'action' => 'deleted',
                                'type' => $targetTx->type,
                                'description' => $deletedDesc,
                                'merchant_name' => $deletedMerchant,
                                'amount_minor' => $deletedAmount,
                                'date' => $deletedDate,
                            ];
                        }
                        continue;
                    }

                    // B. AKSI PENGUBAHAN / KOREKSI / RALAT TRANSAKSI (UPDATE)
                    if ($actionType === 'update') {
                        $targetTx = null;
                        $candidateTxId = ltrim(trim($action['transaction_id'] ?? ''), '#');
                        if (empty($candidateTxId)) {
                            if (preg_match('/(?:#|id\s*:?\s*|transaksi\s+(?:id\s*:?\s*)?)([a-f0-9]{8,36})\b/i', $userMessageTrimmed, $idm)) {
                                $candidateTxId = $idm[1];
                            } elseif (preg_match('/#([a-f0-9]{6,36})\b/i', $userMessageTrimmed, $idm)) {
                                $candidateTxId = $idm[1];
                            }
                        }
                        if (!empty($candidateTxId)) {
                            $targetTx = FinanceTransaction::where('tenant_id', $tenantId)
                                ->where(function ($q) use ($candidateTxId) {
                                    $q->where('id', $candidateTxId)
                                      ->orWhere('id', 'like', $candidateTxId . '%');
                                })->first();
                        }
                        if (!$targetTx) {
                            $targetTx = $this->resolveLastRecordedTransaction($conversation->id, $tenantId, $description);
                        }

                        if ($targetTx) {
                            $updatePayload = [];
                            $resolvedUpdateDate = $this->resolveTransactionDate($userMessageTrimmed, $action['date'] ?? null, $targetTx->transaction_date);
                            if (!empty($resolvedUpdateDate)) {
                                $updatePayload['transaction_date'] = $resolvedUpdateDate;
                            }
                            if ($amountMinor > 0) {
                                $updatePayload['amount_minor'] = $amountMinor;
                            }
                            if (!empty($description)) {
                                $updatePayload['description'] = $description;
                            }
                            if (!empty($fullDetailedNotes)) {
                                $updatePayload['notes'] = $fullDetailedNotes;
                            }
                            if (!empty($merchantName)) {
                                $updatePayload['merchant_name'] = $merchantName;
                            }
                            if (!empty($action['category'])) {
                                $updatePayload['category'] = $action['category'];
                            }
                            if (!empty($action['type']) && in_array(strtolower($action['type']), ['income', 'expense', 'savings', 'transfer'])) {
                                $updatePayload['type'] = strtolower($action['type']);
                            }

                            $updatedTx = $this->transactionService->updateTransaction($targetTx, $updatePayload, $items);
                            $formattedDate = $updatedTx->transaction_date ? \Carbon\Carbon::parse($updatedTx->transaction_date)->format('Y-m-d') : now()->toDateString();

                            $recordedTransactions[] = [
                                'id' => $updatedTx->id,
                                'action' => 'updated',
                                'type' => $updatedTx->type,
                                'description' => $updatedTx->description,
                                'merchant_name' => $updatedTx->merchant_name,
                                'amount_minor' => $updatedTx->amount_minor,
                                'date' => $formattedDate,
                            ];
                            continue;
                        }
                        // Jika targetTx tidak ditemukan sama sekali, lanjut ke fallback create
                    }

                    // C. AKSI PENCATATAN TRANSAKSI BARU (CREATE)
                    if ($amountMinor <= 0) {
                        continue;
                    }

                    $type = strtolower($action['type'] ?? 'expense');
                    if (!in_array($type, ['income', 'expense', 'savings', 'transfer'])) {
                        $type = 'expense';
                    }

                    $resolvedTxDate = $this->resolveTransactionDate($userMessageTrimmed, $action['date'] ?? null);

                    $tx = $this->transactionService->createTransaction([
                        'type' => $type,
                        'amount_minor' => $amountMinor,
                        'description' => $description,
                        'merchant_name' => $merchantName,
                        'category' => $action['category'] ?? null,
                        'transaction_date' => $resolvedTxDate,
                        'notes' => $fullDetailedNotes ?: 'Dicatat secara otomatis melalui Asisten AI',
                    ], $items, $messageAttachmentImages);

                    $formattedDate = $tx->transaction_date ? \Carbon\Carbon::parse($tx->transaction_date)->format('Y-m-d') : now()->toDateString();

                    $recordedTransactions[] = [
                        'id' => $tx->id,
                        'action' => 'created',
                        'type' => $tx->type,
                        'description' => $tx->description,
                        'merchant_name' => $tx->merchant_name,
                        'amount_minor' => $tx->amount_minor,
                        'date' => $formattedDate,
                    ];
                } catch (\Throwable $e) {
                    Log::error('[TenantAssistantService] Gagal mengeksekusi aksi transaksi dari AI: ' . $e->getMessage());
                }
            }

            if (!empty($recordedTransactions)) {
                $meta['recorded_transactions'] = $recordedTransactions;
                $replyContent = $cleanedReply;

                $hasCreate = collect($recordedTransactions)->contains('action', 'created');
                $hasUpdate = collect($recordedTransactions)->contains('action', 'updated');
                $hasDelete = collect($recordedTransactions)->contains('action', 'deleted');

                // Jika aksi adalah pencatatan baru (create), pastikan tidak ada teks salah "Deskripsi diperbarui" atau "diperbarui"
                if ($hasCreate && !$hasUpdate) {
                    $replyContent = preg_replace('/(?:Deskripsi|Transaksi)\s+diperbarui\s*:/i', 'Transaksi berhasil dicatat:', $replyContent);
                    $replyContent = preg_replace('/berhasil\s+diperbarui/i', 'berhasil dicatat', $replyContent);

                    // Sinkronkan penyebutan tanggal di balasan AI jika sempat berbeda
                    $firstCreated = collect($recordedTransactions)->firstWhere('action', 'created');
                    if ($firstCreated && !empty($firstCreated['date'])) {
                        $realDateFormatted = \Carbon\Carbon::parse($firstCreated['date'])->translatedFormat('d F Y');
                        $replyContent = preg_replace('/\b\d{1,2}\s+(?:Jan|Feb|Mar|Apr|Mei|May|Jun|Jul|Agu|Aug|Sep|Okt|Oct|Nov|Des|Dec)[a-z]*\s+\d{4}\b/i', $realDateFormatted, $replyContent);
                    }
                }

                // Bersihkan kalimat matematika janggal/halusinasi jika ada (seperti "Total dua transaksi Rp 30.000 untuk hari ini")
                $replyContent = preg_replace('/\s*Total\s+(?:dua|tiga|\d+)\s+transaksi\s+Rp\s*[\d\.,]+\s+untuk\s+hari\s+ini\.?/i', '', $replyContent);

                // Jika transaksi mencatat pembelian berbasis satuan (misal BBM per liter atau timbangan),
                // pastikan balasan asisten merinci volume dan harga satuannya
                if (!empty($detectedUnitPriceInfo) && $detectedUnitPriceInfo['unit_price'] > 0 && $hasCreate && in_array($detectedUnitPriceInfo['unit'], ['liter', 'ltr', 'lt', 'kg', 'kilo', 'gram', 'gr', 'pcs', 'pc', 'bungkus', 'buah', 'meter'])) {
                    $qtyFormatted = number_format($detectedUnitPriceInfo['quantity'], $detectedUnitPriceInfo['quantity'] == round($detectedUnitPriceInfo['quantity']) ? 0 : 2, ',', '.');
                    $unitPriceFormatted = 'Rp ' . number_format($detectedUnitPriceInfo['unit_price'], 0, ',', '.');
                    $unitLabel = $detectedUnitPriceInfo['unit'];

                    if (stripos($replyContent, (string) $detectedUnitPriceInfo['unit_price']) === false && stripos($replyContent, $unitPriceFormatted) === false) {
                        $detailSnippet = " ({$qtyFormatted} {$unitLabel} @ {$unitPriceFormatted})";
                        if (preg_match('/(Rp\s*[\d\.,]+)/i', $replyContent, $rpm)) {
                            $replyContent = preg_replace('/' . preg_quote($rpm[1], '/') . '/', $rpm[1] . $detailSnippet, $replyContent, 1);
                        }
                    }
                }

                if ($hasUpdate) {
                    $replyContent = preg_replace('/Transaksi\s+dicatat\s*:/i', 'Transaksi berhasil diperbarui:', $replyContent);
                    if (empty(trim($replyContent)) || preg_match('/(?:Terjadi kendala saat menghubungi layanan AI|cURL error)/i', $replyContent) || preg_match('/(?:Koreksi tanggal\. Selesai\.)/i', $replyContent)) {
                        $firstUp = collect($recordedTransactions)->firstWhere('action', 'updated');
                        $upDate = $firstUp['date'] ? \Carbon\Carbon::parse($firstUp['date'])->translatedFormat('d F Y') : 'hari ini';
                        $shortId = '#' . substr($firstUp['id'], 0, 8);
                        $replyContent = "Transaksi {$shortId} ('{$firstUp['description']}') telah berhasil diperbarui ke tanggal {$upDate}.";
                    }
                } elseif ($hasDelete) {
                    $replyContent = preg_replace('/Transaksi\s+dicatat\s*:/i', 'Transaksi berhasil dihapus:', $replyContent);
                    if (empty(trim($replyContent))) {
                        $replyContent = "Transaksi berhasil dihapus dari daftar mutasi.";
                    }
                } elseif (empty(trim($replyContent))) {
                    $firstTx = $recordedTransactions[0];
                    $nominalFormatted = 'Rp ' . number_format($firstTx['amount_minor'] ?? 0, 0, ',', '.');
                    $replyContent = "Transaksi '{$firstTx['description']}' sebesar {$nominalFormatted} telah berhasil dicatat ke dalam sistem.";
                }
            } elseif ($isExplicitCreate && !empty($parsedActions)) {
                // Jika pengguna meminta pencatatan transaksi tetapi eksekusi database gagal,
                // cegah asisten memberikan klaim berhasil palsu
                if (preg_match('/(?:Tercatat|Berhasil\s+dicatat|Sudah\s+dicatat)/i', $replyContent)) {
                    $replyContent = "Terjadi kendala saat menyimpan mutasi transaksi ke dalam sistem. Mohon coba ulangi instruksi Anda.";
                }
            }
        }

        // Jika pengguna menyatakan koreksi/salah tapi belum menyebutkan rincian nilai pengganti yang baru,
        // sebutkan transaksi mutasi terakhir yang relevan beserta ID-nya agar pengguna mudah memperbaikinya.
        if ($isCorrectionIntent && empty($recordedTransactions)) {
            $lastTx = $this->resolveLastRecordedTransaction($conversation->id, $tenantId);
            if ($lastTx) {
                $lastShortId = '#' . substr($lastTx->id, 0, 8);
                if (stripos($replyContent, $lastShortId) === false) {
                    $amtStr = MoneyHelper::formatIdr($lastTx->amount_minor);
                    $replyContent .= "\n\nTransaksi terakhir yang terdeteksi: {$lastShortId} ('{$lastTx->description}', {$amtStr}). Anda dapat menyebutkan bagian yang ingin diperbaiki (misal: 'ubah {$lastShortId} nominal jadi 40rb' atau 'ganti bakso jadi 15rb').";
                }
            }
        }

        // 6b. Deteksi dan Eksekusi Tindakan Tagihan & Pengingat (Reminder Actions)
        $recordedReminders = [];
        [$parsedReminderActions, $cleanedFromReminder] = $this->extractReminderActions($replyContent, $userMessageText);
        if (trim($cleanedFromReminder) !== '') {
            $replyContent = $cleanedFromReminder;
        }
        if ($viewerBlocked) {
            $parsedReminderActions = [];
        }

        if (!empty($parsedReminderActions)) {
            foreach ($parsedReminderActions as $remAction) {
                try {
                    $rawRemAction = strtolower($remAction['action'] ?? 'create');
                    $remTitle = trim($remAction['title'] ?? '');
                    if (empty($remTitle)) {
                        $remTitle = 'Tagihan Rutin';
                    }

                    $remAmount = (int) ($remAction['amount_minor'] ?? 0);
                    if ($remAmount <= 0 && !empty($remAction['amount'])) {
                        $remAmount = (int) round((float) $remAction['amount']);
                    }
                    if ($remAmount <= 0) {
                        $remAmount = $this->parseIndonesianNominal($userMessageTrimmed);
                    }

                    $remInterval = strtolower($remAction['repeat_interval'] ?? 'monthly');
                    if (!in_array($remInterval, ['once', 'daily', 'weekly', 'monthly', 'yearly'])) {
                        $remInterval = 'monthly';
                    }

                    $remDueDate = $this->calculateNextDueDate($remAction['due_date'] ?? null, $remInterval, $userMessageTrimmed);

                    // A. AKSI HAPUS TAGIHAN
                    if ($rawRemAction === 'delete') {
                        $targetRem = null;
                        if (!empty($remAction['reminder_id'])) {
                            $targetRem = FinanceReminder::where('tenant_id', $tenantId)->find($remAction['reminder_id']);
                        }
                        if (!$targetRem && !empty($remTitle)) {
                            $targetRem = FinanceReminder::where('tenant_id', $tenantId)
                                ->where('title', 'like', '%' . $remTitle . '%')
                                ->orderBy('created_at', 'desc')
                                ->first();
                        }
                        if ($targetRem) {
                            $deletedTitle = $targetRem->title;
                            $deletedAmount = $targetRem->amount_minor;
                            $targetRem->delete();
                            $recordedReminders[] = [
                                'id' => $targetRem->id,
                                'action' => 'deleted',
                                'title' => $deletedTitle,
                                'amount_minor' => $deletedAmount,
                                'due_date' => $targetRem->due_date ? \Carbon\Carbon::parse($targetRem->due_date)->format('Y-m-d') : null,
                                'repeat_interval' => $targetRem->repeat_interval,
                            ];
                        }
                        continue;
                    }

                    // B. AKSI PERBARUI / EDIT TAGIHAN (UPDATE)
                    if ($rawRemAction === 'update') {
                        $targetRem = null;
                        if (!empty($remAction['reminder_id'])) {
                            $targetRem = FinanceReminder::where('tenant_id', $tenantId)->find($remAction['reminder_id']);
                        }
                        if (!$targetRem && !empty($remTitle)) {
                            $targetRem = FinanceReminder::where('tenant_id', $tenantId)
                                ->where('title', 'like', '%' . $remTitle . '%')
                                ->orderBy('created_at', 'desc')
                                ->first();
                        }
                        if ($targetRem) {
                            if ($remAmount > 0) $targetRem->amount_minor = $remAmount;
                            if (!empty($remTitle)) $targetRem->title = $remTitle;
                            if (!empty($remDueDate)) $targetRem->due_date = $remDueDate;
                            if (!empty($remInterval)) $targetRem->repeat_interval = $remInterval;
                            $targetRem->updated_by = auth()->id() ?: null;
                            $targetRem->save();

                            $recordedReminders[] = [
                                'id' => $targetRem->id,
                                'action' => 'updated',
                                'title' => $targetRem->title,
                                'amount_minor' => $targetRem->amount_minor,
                                'due_date' => $targetRem->due_date ? \Carbon\Carbon::parse($targetRem->due_date)->format('Y-m-d') : null,
                                'repeat_interval' => $targetRem->repeat_interval,
                            ];
                            continue;
                        }
                    }

                    // C. AKSI JADWALKAN TAGIHAN BARU (CREATE)
                    if ($remAmount <= 0) {
                        continue;
                    }

                    $reminder = new FinanceReminder();
                    $reminder->id = (string) Str::uuid();
                    $reminder->tenant_id = $tenantId;
                    $reminder->title = $remTitle;
                    $reminder->amount_minor = $remAmount;
                    $reminder->currency = 'IDR';
                    $reminder->due_date = $remDueDate;
                    $reminder->repeat_interval = $remInterval;
                    $reminder->description = $remAction['description'] ?? "Jadwal {$remTitle} {$remInterval}";
                    $reminder->status = 'pending';
                    $reminder->created_by = auth()->id() ?: null;

                    // Cari kategori tagihan/utilitas yang cocok
                    $category = FinanceCategory::where('tenant_id', $tenantId)
                        ->where('is_active', true)
                        ->where('category_type', 'expense')
                        ->where(function ($q) use ($remTitle) {
                            $q->where('name', 'like', '%Tagihan%')
                              ->orWhere('name', 'like', '%Utilitas%')
                              ->orWhere('name', 'like', '%Server%')
                              ->orWhere('name', 'like', '%Langganan%')
                              ->orWhere('name', 'like', '%Operasional%');
                        })->first();

                    if ($category) {
                        $reminder->category_id = $category->id;
                    }

                    $reminder->save();

                    $recordedReminders[] = [
                        'id' => $reminder->id,
                        'action' => 'created',
                        'title' => $reminder->title,
                        'amount_minor' => $reminder->amount_minor,
                        'due_date' => $reminder->due_date ? \Carbon\Carbon::parse($reminder->due_date)->format('Y-m-d') : null,
                        'repeat_interval' => $reminder->repeat_interval,
                    ];
                } catch (\Throwable $e) {
                    Log::error('[TenantAssistantService] Gagal mengeksekusi aksi tagihan/pengingat: ' . $e->getMessage());
                }
            }

            if (!empty($recordedReminders)) {
                $meta['recorded_reminders'] = $recordedReminders;
                $replyContent = $cleanedFromReminder;

                // Cegah respon halusinasi "Fitur tambah jadwal tagihan via chat belum tersedia"
                if (preg_match('/Fitur\s+tambah\s+jadwal\s+tagihan\s+via\s+chat\s+belum\s+tersedia/i', $replyContent) ||
                    preg_match('/Input\s+manual\s+lewat\s+menu\s+Tagihan/i', $replyContent) ||
                    empty(trim($replyContent))) {
                    $firstRem = $recordedReminders[0];
                    $nominalFormatted = MoneyHelper::formatIdr((int) $firstRem['amount_minor']);
                    $dueDateFormatted = $firstRem['due_date'] ? \Carbon\Carbon::parse($firstRem['due_date'])->translatedFormat('d F Y') : 'sesuai jadwal';
                    $intervalLabel = match ($firstRem['repeat_interval'] ?? 'monthly') {
                        'monthly' => 'setiap bulan',
                        'weekly' => 'setiap minggu',
                        'yearly' => 'setiap tahun',
                        'daily' => 'setiap hari',
                        default => 'sekali',
                    };
                    $replyContent = "Baik, jadwal tagihan {$firstRem['title']} sebesar {$nominalFormatted} (jatuh tempo {$dueDateFormatted}, {$intervalLabel}) telah berhasil dimasukkan ke dalam daftar Tagihan & Pengingat.";
                }
            }
        }

        // 6c. Deteksi dan Eksekusi Tindakan Tabungan (Savings Actions)
        $recordedSavings = [];
        [$parsedSavingsActions, $cleanedFromSavings] = $this->extractSavingsActions($replyContent, $userMessageText);
        if (trim($cleanedFromSavings) !== '') {
            $replyContent = $cleanedFromSavings;
        }
        if ($viewerBlocked) {
            $parsedSavingsActions = [];
        }

        if (!empty($parsedSavingsActions)) {
            foreach ($parsedSavingsActions as $savAction) {
                try {
                    $rawSavAction = strtolower($savAction['action'] ?? 'create');
                    $savName = trim($savAction['name'] ?? '');
                    if (empty($savName)) {
                        $savName = 'Tabungan Impian';
                    }

                    // A. AKSI HAPUS TARGET TABUNGAN
                    if ($rawSavAction === 'delete') {
                        $targetSav = null;
                        if (!empty($savAction['savings_id'])) {
                            $targetSav = FinanceSavings::where('tenant_id', $tenantId)->find($savAction['savings_id']);
                        }
                        if (!$targetSav && !empty($savName)) {
                            $targetSav = FinanceSavings::where('tenant_id', $tenantId)
                                ->where('name', 'like', '%' . $savName . '%')
                                ->orderBy('created_at', 'desc')
                                ->first();
                        }
                        if ($targetSav) {
                            $deletedName = $targetSav->name;
                            $deletedTarget = $targetSav->target_amount_minor;
                            $targetSav->delete();
                            $recordedSavings[] = [
                                'id' => $targetSav->id,
                                'action' => 'deleted',
                                'name' => $deletedName,
                                'target_amount_minor' => $deletedTarget,
                            ];
                        }
                        continue;
                    }

                    // B. AKSI MENABUNG / SETOR DANA KE TABUNGAN (DEPOSIT)
                    if ($rawSavAction === 'deposit') {
                        $depAmount = (int) ($savAction['amount_minor'] ?? 0);
                        if ($depAmount <= 0 && !empty($savAction['amount'])) {
                            $depAmount = (int) round((float) $savAction['amount']);
                        }
                        if ($depAmount <= 0) {
                            $depAmount = $this->parseIndonesianNominal($userMessageTrimmed);
                        }
                        if ($depAmount <= 0) {
                            if (preg_match('/(?:sebesar|senilai|total)?\s*(?:Rp\.?|IDR)?\s*([\d\.,]+(?:\s*(?:ribu|rb|k|juta|jt))?)/i', $replyContent, $sam)) {
                                $depAmount = $this->parseIndonesianNominal($sam[1]);
                            }
                        }

                        if ($depAmount > 0) {
                            $targetSav = null;
                            if (!empty($savAction['savings_id'])) {
                                $targetSav = FinanceSavings::where('tenant_id', $tenantId)->find($savAction['savings_id']);
                            }
                            if (!$targetSav && !empty($savName)) {
                                $targetSav = FinanceSavings::where('tenant_id', $tenantId)
                                    ->where('name', 'like', '%' . $savName . '%')
                                    ->orderBy('created_at', 'desc')
                                    ->first();
                            }
                            // Jika belum ada pos tabungan bernama itu, buatkan pos tabungan baru otomatis
                            if (!$targetSav) {
                                $targetSav = new FinanceSavings();
                                $targetSav->id = (string) Str::uuid();
                                $targetSav->tenant_id = $tenantId;
                                $targetSav->name = $savName;
                                $targetSav->target_amount_minor = $depAmount * 10;
                                $targetSav->current_amount_minor = 0;
                                $targetSav->currency = 'IDR';
                                $targetSav->start_date = now()->toDateString();
                                $targetSav->status = 'active';
                                $targetSav->created_by = auth()->id() ?: null;
                                $targetSav->save();
                            }

                            $targetSav->current_amount_minor += $depAmount;
                            if ($targetSav->target_amount_minor > 0 && $targetSav->current_amount_minor >= $targetSav->target_amount_minor) {
                                $targetSav->status = 'completed';
                            }
                            $targetSav->save();

                            // Catat transaksi mutasi kas bertipe savings agar buku kas sinkron
                            try {
                                $this->transactionService->createTransaction([
                                    'type' => 'savings',
                                    'amount_minor' => $depAmount,
                                    'description' => "Setoran Tabungan: {$targetSav->name}",
                                    'transaction_date' => now()->toDateString(),
                                    'notes' => 'Setoran tabungan via Asisten AI',
                                ]);
                            } catch (\Throwable $te) {
                                Log::warning('[TenantAssistantService] Gagal mencatat transaksi kas tabungan: ' . $te->getMessage());
                            }

                            $recordedSavings[] = [
                                'id' => $targetSav->id,
                                'action' => 'deposited',
                                'name' => $targetSav->name,
                                'amount_minor' => $depAmount,
                                'current_amount_minor' => $targetSav->current_amount_minor,
                                'target_amount_minor' => $targetSav->target_amount_minor,
                                'progress_percent' => $targetSav->progress_percent,
                            ];
                        }
                        continue;
                    }

                    // C. AKSI MENARIK DANA TABUNGAN (WITHDRAW)
                    if ($rawSavAction === 'withdraw') {
                        $wthAmount = (int) ($savAction['amount_minor'] ?? 0);
                        if ($wthAmount <= 0) {
                            $wthAmount = $this->parseIndonesianNominal($userMessageTrimmed);
                        }
                        if ($wthAmount <= 0) {
                            if (preg_match('/(?:sebesar|senilai|total)?\s*(?:Rp\.?|IDR)?\s*([\d\.,]+(?:\s*(?:ribu|rb|k|juta|jt))?)/i', $replyContent, $sam)) {
                                $wthAmount = $this->parseIndonesianNominal($sam[1]);
                            }
                        }

                        if ($wthAmount > 0) {
                            $targetSav = FinanceSavings::where('tenant_id', $tenantId)
                                ->where('name', 'like', '%' . $savName . '%')
                                ->orderBy('created_at', 'desc')
                                ->first();

                            if ($targetSav) {
                                $targetSav->current_amount_minor = max(0, $targetSav->current_amount_minor - $wthAmount);
                                if ($targetSav->status === 'completed' && $targetSav->current_amount_minor < $targetSav->target_amount_minor) {
                                    $targetSav->status = 'active';
                                }
                                $targetSav->save();

                                try {
                                    $this->transactionService->createTransaction([
                                        'type' => 'income',
                                        'amount_minor' => $wthAmount,
                                        'description' => "Penarikan Tabungan: {$targetSav->name}",
                                        'transaction_date' => now()->toDateString(),
                                        'notes' => 'Penarikan tabungan via Asisten AI',
                                    ]);
                                } catch (\Throwable $te) {
                                    Log::warning('[TenantAssistantService] Gagal mencatat transaksi penarikan tabungan: ' . $te->getMessage());
                                }

                                $recordedSavings[] = [
                                    'id' => $targetSav->id,
                                    'action' => 'withdrawn',
                                    'name' => $targetSav->name,
                                    'amount_minor' => $wthAmount,
                                    'current_amount_minor' => $targetSav->current_amount_minor,
                                    'target_amount_minor' => $targetSav->target_amount_minor,
                                    'progress_percent' => $targetSav->progress_percent,
                                ];
                            }
                        }
                        continue;
                    }

                    // D. AKSI MEMBUAT TARGET TABUNGAN BARU (CREATE)
                    $targetAmount = (int) ($savAction['target_amount_minor'] ?? 0);
                    if ($targetAmount <= 0 && !empty($savAction['amount'])) {
                        $targetAmount = (int) round((float) $savAction['amount']);
                    }
                    if ($targetAmount <= 0) {
                        $targetAmount = $this->parseIndonesianNominal($userMessageTrimmed);
                    }
                    if ($targetAmount <= 0) {
                        if (preg_match('/(?:target|sebesar|senilai)?\s*(?:Rp\.?|IDR)?\s*([\d\.,]+(?:\s*(?:ribu|rb|k|juta|jt))?)/i', $replyContent, $sam)) {
                            $targetAmount = $this->parseIndonesianNominal($sam[1]);
                        }
                    }

                    if ($targetAmount < 0) {
                        $targetAmount = 0;
                    }

                    $initialAmount = (int) ($savAction['current_amount_minor'] ?? 0);
                    $targetDate = !empty($savAction['target_date']) ? $savAction['target_date'] : null;

                    $savings = new FinanceSavings();
                    $savings->id = (string) Str::uuid();
                    $savings->tenant_id = $tenantId;
                    $savings->name = $savName;
                    $savings->target_amount_minor = $targetAmount;
                    $savings->current_amount_minor = $initialAmount;
                    $savings->currency = 'IDR';
                    $savings->start_date = now()->toDateString();
                    $savings->target_date = $targetDate;
                    $savings->notes = $savAction['notes'] ?? "Target tabungan {$savName}";
                    $savings->status = ($initialAmount >= $targetAmount && $targetAmount > 0) ? 'completed' : 'active';
                    $savings->created_by = auth()->id() ?: null;
                    $savings->save();

                    $recordedSavings[] = [
                        'id' => $savings->id,
                        'action' => 'created',
                        'name' => $savings->name,
                        'target_amount_minor' => $savings->target_amount_minor,
                        'current_amount_minor' => $savings->current_amount_minor,
                        'target_date' => $savings->target_date ? \Carbon\Carbon::parse($savings->target_date)->format('Y-m-d') : null,
                        'progress_percent' => $savings->progress_percent,
                    ];
                } catch (\Throwable $e) {
                    Log::error('[TenantAssistantService] Gagal mengeksekusi aksi tabungan: ' . $e->getMessage());
                }
            }

            if (!empty($recordedSavings)) {
                $meta['recorded_savings'] = $recordedSavings;
                $replyContent = $cleanedFromSavings;

                // Cegah respon halusinasi penolakan
                if (preg_match('/Fitur\s+(?:tambah|buat)?\s*tabungan\s+via\s+chat\s+belum\s+tersedia/i', $replyContent) ||
                    preg_match('/Input\s+manual\s+lewat\s+menu\s+Tabungan/i', $replyContent) ||
                    empty(trim($replyContent))) {
                    $firstSav = $recordedSavings[0];
                    if (($firstSav['action'] ?? '') === 'deposited') {
                        $amtStr = MoneyHelper::formatIdr((int) $firstSav['amount_minor']);
                        $currStr = MoneyHelper::formatIdr((int) $firstSav['current_amount_minor']);
                        $targetStr = MoneyHelper::formatIdr((int) $firstSav['target_amount_minor']);
                        $pct = $firstSav['progress_percent'] ?? 0;
                        $replyContent = "Baik, setoran sebesar {$amtStr} ke pos tabungan '{$firstSav['name']}' telah berhasil dicatat. Saldo saat ini: {$currStr} dari target {$targetStr} ({$pct}%).";
                    } elseif (($firstSav['action'] ?? '') === 'withdrawn') {
                        $amtStr = MoneyHelper::formatIdr((int) $firstSav['amount_minor']);
                        $currStr = MoneyHelper::formatIdr((int) $firstSav['current_amount_minor']);
                        $replyContent = "Baik, penarikan sebesar {$amtStr} dari pos tabungan '{$firstSav['name']}' telah berhasil dicatat. Sisa saldo tabungan: {$currStr}.";
                    } elseif (($firstSav['action'] ?? '') === 'deleted') {
                        $replyContent = "Pos tabungan '{$firstSav['name']}' telah berhasil dihapus dari sistem.";
                    } else {
                        $targetStr = MoneyHelper::formatIdr((int) $firstSav['target_amount_minor']);
                        $targetDateStr = !empty($firstSav['target_date']) ? ", target pencapaian " . \Carbon\Carbon::parse($firstSav['target_date'])->translatedFormat('d F Y') : '';
                        $replyContent = "Baik, target tabungan '{$firstSav['name']}' sebesar {$targetStr}{$targetDateStr} telah berhasil dibuat ke dalam daftar Tabungan Impian.";
                    }
                }
            }
        }

        // 7. Bersihkan kalimat penutup klise repetitif (seperti "Ada transaksi lain?", "Transaksi lain?")
        $replyContent = $this->cleanRepetitiveClosingPhrases($replyContent);

        // 7a. Pastikan format teks sistem internal tidak pernah bocor ke antarmuka pengguna
        $replyContent = preg_replace('/\[(?:Info Sistem|System Info):\s*(?:Mutasi yang diproses|Processed transactions?).*?\]/is', '', $replyContent);
        $replyContent = preg_replace('/ID:\s*`?[a-f0-9\-]{8,36}`?\s*(?:\(contoh\s+ID\s+baru\))?\.?/i', '', $replyContent);
        $replyContent = preg_replace('/->\s*`?skipped:[^`\n]+`?\.?/i', '', $replyContent);
        $replyContent = trim(preg_replace('/\n{3,}/', "\n\n", $replyContent));

        // 7b. Ekstraksi atau Pembuatan Visualisasi Grafik Apache ECharts
        $chartOption = $this->extractChartOption($replyContent, $userMessageText, $tenantId);
        if (!empty($chartOption)) {
            $meta['chart_option'] = $chartOption;
        }

        // 8. Simpan respon asisten
        $assistantMessage = AiMessage::create([
            'id' => (string) Str::uuid(),
            'conversation_id' => $conversation->id,
            'tenant_id' => $tenantId,
            'role' => 'assistant',
            'content' => $replyContent,
            'metadata' => array_merge($meta, [
                'tokens_used' => $tokensUsed,
            ]),
        ]);

        return $assistantMessage;
    }




















    /**
     * Pindai struk dari lampiran chat (pipeline OCR yang sama dengan menu Pindai Struk)
     * dan simpan draf untuk ditinjau pengguna sebelum dicatat sebagai transaksi.
     */
    public function sendReceiptScan(AiConversation $conversation, UploadedFile $file, string $userMessageText = ''): AiMessage
    {
        ignore_user_abort(true);
        @set_time_limit(180);

        $tenantId = TenantContext::id();
        $userId = auth()->id();

        if ($conversation->tenant_id !== $tenantId) {
            throw new \Illuminate\Auth\Access\AuthorizationException('Percakapan ini berada di luar ruang Anda.');
        }

        if ($conversation->user_id !== $userId && !auth()->user()?->is_super_admin) {
            throw new \Illuminate\Auth\Access\AuthorizationException('Anda tidak memiliki akses ke percakapan ini.');
        }

        PlatformAiService::applyRuntimeConfig();

        $scan = app(ReceiptOcrService::class)->processUpload($file);
        $extracted = is_array($scan->extracted_json) ? $scan->extracted_json : [];
        $images = is_array($scan->images) ? $scan->images : [];
        $attachment = $images[0] ?? null;

        $caption = trim($userMessageText) !== ''
            ? trim($userMessageText)
            : 'Pindai struk: ' . $file->getClientOriginalName();

        AiMessage::create([
            'id' => (string) Str::uuid(),
            'conversation_id' => $conversation->id,
            'tenant_id' => $tenantId,
            'role' => 'user',
            'content' => $caption,
            'metadata' => $attachment !== null ? ['attachment' => [
                'url' => $attachment['url'] ?? '',
                'mime' => $scan->mime_type ?: '',
            ]] : null,
        ]);

        if ($conversation->title === 'Percakapan Baru') {
            $conversation->update(['title' => mb_strimwidth($caption, 0, 40, '...')]);
        }

        $merchant = (string) ($extracted['merchant_name'] ?? 'Struk');
        $totalMinor = (int) ($extracted['total_minor'] ?? 0);
        $date = $extracted['transaction_date'] ?? null;
        $itemCount = is_array($extracted['items'] ?? null) ? count($extracted['items']) : 0;
        $slug = TenantContext::get()?->slug;

        $lines = [
            "Struk berhasil dipindai: {$merchant} — " . MoneyHelper::formatIdr($totalMinor) . '.',
            'Tanggal transaksi: ' . ($date ?: 'tidak terbaca, isi manual saat konfirmasi') . '.',
        ];
        if ($itemCount > 0) {
            $lines[] = "{$itemCount} item terdeteksi.";
        }
        if (!empty($extracted['receipt_number'])) {
            $lines[] = 'Nomor struk: ' . $extracted['receipt_number'];
        }
        $lines[] = 'Periksa rincian lalu simpan lewat tombol konfirmasi. Belum ada transaksi yang dicatat otomatis.';

        return AiMessage::create([
            'id' => (string) Str::uuid(),
            'conversation_id' => $conversation->id,
            'tenant_id' => $tenantId,
            'role' => 'assistant',
            'content' => implode("\n", $lines),
            'metadata' => [
                'receipt_scan' => [
                    'id' => $scan->id,
                    'merchant_name' => $merchant,
                    'total_minor' => $totalMinor,
                    'transaction_date' => $date,
                    'items_count' => $itemCount,
                    'confirm_url' => $slug ? "/t/{$slug}/apps/pekan/receipt-scan?scan_id={$scan->id}" : null,
                    'attachment' => $attachment,
                ],
            ],
        ]);
    }

}
