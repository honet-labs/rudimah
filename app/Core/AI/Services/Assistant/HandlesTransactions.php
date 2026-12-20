<?php

namespace App\Core\AI\Services\Assistant;

use App\Core\AI\Models\AiMessage;
use App\Core\Tenancy\TenantContext;
use App\Modules\Pekan\Models\FinanceTransaction;

trait HandlesTransactions
{
    /**
     * Mengekstrak instruksi pencatatan transaksi baik dari blok JSON terstruktur,
     * format info sistem teknis, narasi konfirmasi asisten, maupun dari pesan eksplisit pengguna.
     */
    protected function extractTransactionActions(string $replyContent, string $userMessageText, ?string $conversationId = null, ?string $tenantId = null): array
    {
        // 0. Cegah pencatatan mutasi transaksi jika pesan pengguna berupa pertanyaan/permintaan informasi.
        // Kata benda seperti "makan", "beli", atau "bayar" di dalam pertanyaan tidak boleh dianggap perintah mencatat;
        // hanya kata kerja perintah eksplisit (catat/simpan/masukkan/dst.) yang membuka jalan pencatatan.
        $hasExplicitRecordVerb = (bool) preg_match('/\b(?:tolong\s+|segera\s+|mohon\s+)?(?:catat(?:kan|in)?|catet(?:in)?|nyatet|simpan(?:kan)?|masuk(?:in|kan)?|input(?:kan)?|tambah(?:kan)?\s+(?:transaksi|mutasi|pengeluaran|pemasukan|catatan)|buatkan\s+(?:transaksi|mutasi)|catat\s+ulang|catet\s+ulang|masukkan\s+ulang)\b/i', $userMessageText);
        $isInformationalQuery = !$hasExplicitRecordVerb && (
            str_contains($userMessageText, '?')
            || (bool) preg_match('/^\s*(berapa|apa|apakah|kapan|mana|dimana|di\s+mana|siapa|bagaimana|gimana|kenapa|mengapa|bisakah|boleh|tanya|mau\s+tanya|saya\s+(?:mau|ingin)\s+(?:tanya|tahu|lihat|cek)|tolong\s+(?:tampilkan|cek|jelaskan|info)|info|cek|lihat|tampilkan|daftar|ringkas|total|hitung|tunjukkan|pengeluaran|pemasukan|rekap|laporan)\b/i', $userMessageText)
            || (bool) preg_match('/\b(berapa|bagaimana|gimana|kenapa|mengapa|apakah)\b/i', $userMessageText)
            // Permintaan laporan/rincian/riwayat bukan perintah mencatat mutasi baru.
            || (bool) preg_match('/\b(rincian|detail|rinci|riwayat|rekap|laporan|periode|rentang|grafik|chart|diagram|visualisasi)\b/i', $userMessageText)
            || (bool) preg_match('/\bdata\s+(?:transaksi|mutasi|keuangan|pengeluaran|pemasukan|belanja)\b/i', $userMessageText)
            || (bool) preg_match('/\b(?:minta|mohon|tolong|mau|ingin|bisa(?:kah)?)\s+(?:lihat|tampilkan|berikan|kirim|cek|data|rincian|daftar|riwayat|rekap|laporan)\b/i', $userMessageText)
            || (bool) preg_match('/\b(?:dari|sejak)\s+(?:tanggal\s+)?\d{1,2}\b.*?\b(?:sampai|hingga)\b/i', $userMessageText)
        );

        $isNegatedOrQuestion = (bool) preg_match('/\b(belum|jangan|tidak|bukan|kok|kenapa|mengapa)\s+(?:pernah\s+)?(?:di)?(?:catat|catet|simpan|masuk|input|perbarui|update)\b/i', $userMessageText)
            && !preg_match('/\b(tolong\s+(?:catat|catet)|sekarang\s+(?:catat|catet)|catat\s+ulang|catet\s+ulang|masukkan\s+ulang|buatkan\s+baru)\b/i', $userMessageText);

        $isReminderScheduleIntent = (bool) preg_match('/\b(?:masuk(?:in|kan)?|jadwal(?:kan)?|tambah(?:kan)?|catat|catet|simpan|buat(?:kan)?|ingatkan)\s+(?:ini\s+)?(?:ke\s+tagihan|tagihan|jadwal\s+tagihan|pengingat)\b/i', $userMessageText)
            || (bool) preg_match('/\b(jadwal(?:kan)?|pengingat)\s+tagihan\b/i', $userMessageText)
            || (bool) preg_match('/\btagihan\b.*?\b(?:setiap|tiap|jatuh\s+tempo|bulanan|mingguan|tahunan)\b/i', $userMessageText)
            || (bool) preg_match('/\btagihan\s+([A-Za-z0-9\s]{2,30}?)\s+(?:sebesar\s+)?(?:rp\.?|idr)?\s*[\d\.,]+(?:\s*(?:ribu|rb|k|juta|jt))?/i', $userMessageText);

        $isSavingsIntent = (bool) preg_match('/\b(?:buat(?:kan)?|tambah(?:kan)?|bikin|pos)\s+(?:target\s+)?tabungan\b/i', $userMessageText)
            || (bool) preg_match('/\b(?:nabung|menabung|setor|setorkan|tabung|simpan)\s+.*?\b(?:ke|untuk|buat|di)\s+(?:tabungan|pos\s+tabungan)\b/i', $userMessageText)
            || (bool) preg_match('/\b(?:nabung|menabung|tabung)\s+(?:sebesar\s+)?(?:rp\.?|idr)?\s*[\d\.,]+(?:\s*(?:ribu|rb|k|juta|jt))?/i', $userMessageText)
            || (bool) preg_match('/\b(?:tarik|ambil)\s+.*?dari\s+tabungan\b/i', $userMessageText)
            || (bool) preg_match('/\b(?:hapus|batalkan)\s+(?:target\s+)?tabungan\b/i', $userMessageText);

        if ($isInformationalQuery || $isNegatedOrQuestion || $isReminderScheduleIntent || $isSavingsIntent) {
            // Bersihkan blok kode JSON action jika model AI keliru menyertakannya saat menjawab pertanyaan informasi atau penjadwalan tagihan/tabungan
            return [[], $this->stripTransactionActionBlocks($replyContent)];
        }

        // Gerbang tulis deterministik: jangan pernah mengubah database hanya karena model AI
        // menyertakan blok aksi. Harus ada permintaan tulis dari pengguna.
        $hasWriteIntent = $hasExplicitRecordVerb
            || (bool) preg_match('/\b(hapus|batalkan|delete|ubah|rubah|ralat|koreksi|ganti|edit|revisi)\b/i', $userMessageText)
            || (
                (bool) preg_match('/\b(beli|makan|minum|jajan|belanja|bayar|transfer|gaji|honor|upah|bensin|parkir|pulsa|listrik|obat|kopi|sarapan)\b/i', $userMessageText)
                && (bool) preg_match('/\d/', $userMessageText)
            );

        if (!$hasWriteIntent) {
            return [[], $this->stripTransactionActionBlocks($replyContent)];
        }

        // 1. Ekstraksi Primer: Blok ```json:transaction_action ... ``` atau ```transaction_action ... ``` atau ```json ... ```
        if (preg_match('/```(?:json:transaction_action|transaction_action|json)?\s*([\s\S]*?)\s*```/i', $replyContent, $fenceMatches)) {
            $codeBlock = trim($fenceMatches[1]);
            if (preg_match('/(\[\s*[\s\S]*\s*\]|\{\s*[\s\S]*\s*\})/s', $codeBlock, $jsonMatches)) {
                $rawJson = trim($jsonMatches[1]);
                $cleanJson = preg_replace('/,\s*([\]\}])/', '$1', $rawJson);
                $parsed = json_decode($cleanJson, true);
                if (is_array($parsed) && !empty($parsed)) {
                    $firstElement = isset($parsed[0]) ? $parsed[0] : $parsed;
                    $isTxPayload = isset($firstElement['type'])
                        || isset($firstElement['amount_minor'])
                        || (isset($firstElement['action']) && in_array(strtolower($firstElement['action']), ['create', 'update', 'delete']) && !isset($firstElement['repeat_interval']) && !isset($firstElement['target_amount_minor']));
                    if ($isTxPayload) {
                        $cleaned = trim(str_replace($fenceMatches[0], '', $replyContent));
                        $cleaned = preg_replace('/\[(?:Info Sistem|System Info):\s*(?:Mutasi yang diproses|Processed transactions?).*?\]/is', '', $cleaned);
                        return [isset($parsed['type']) || isset($parsed['action']) ? [$parsed] : $parsed, trim($cleaned)];
                    }
                }
            }
        }

        // 2. Ekstraksi Sekunder: JSON array mentah tanpa markdown fence
        if (preg_match('/(\[\s*\{\s*"(?:type|action)"\s*:[\s\S]*?"amount_minor"\s*:[\s\S]*?\}\s*\])/i', $replyContent, $matches)) {
            $rawJson = trim($matches[1]);
            $cleanJson = preg_replace('/,\s*([\]\}])/', '$1', $rawJson);
            $parsed = json_decode($cleanJson, true);
            if (is_array($parsed) && !empty($parsed)) {
                $cleaned = trim(str_replace($matches[0], '', $replyContent));
                $cleaned = preg_replace('/\[(?:Info Sistem|System Info):\s*(?:Mutasi yang diproses|Processed transactions?).*?\]/is', '', $cleaned);
                return [$parsed, trim($cleaned)];
            }
        }

        // 3. Ekstraksi Aksi Koreksi / Ralat / Ubah Transaksi (UPDATE Intent dari Bahasa Alami Pengguna atau Asisten)
        $isUpdateOrCorrectionIntent = (bool) preg_match('/\b(ubah|rubah|ganti|ralat|koreksi|revisi|edit|ko\s+tanggal|kok\s+tanggal|masih\s+tanggal|bukan\s+tanggal|sekarang\s+kan\s+tanggal)\b/i', $userMessageText)
            || (bool) preg_match('/bukan\b.*?\btapi\b/i', $userMessageText)
            || (bool) preg_match('/\b(diubah|berhasil\s+diubah|berhasil\s+diperbarui|telah\s+diperbarui)\b/i', $replyContent);

        if ($isUpdateOrCorrectionIntent) {
            $candidateTxId = null;
            if (preg_match('/(?:#|id\s*:?\s*|transaksi\s+(?:id\s*:?\s*)?)([a-f0-9]{8,36})\b/i', $userMessageText, $uidM)) {
                $candidateTxId = $uidM[1];
            } elseif (preg_match('/#([a-f0-9]{6,36})\b/i', $userMessageText, $uidM2)) {
                $candidateTxId = $uidM2[1];
            } elseif (preg_match('/\bID\s*`?([a-f0-9]{8,36})`?/i', $replyContent, $ridM)) {
                $candidateTxId = $ridM[1];
            }

            $currentTenantId = $tenantId ?: TenantContext::id();
            $targetTx = null;
            if ($candidateTxId && $currentTenantId) {
                $targetTx = FinanceTransaction::where('tenant_id', $currentTenantId)
                    ->where(function ($q) use ($candidateTxId) {
                        $q->where('id', $candidateTxId)
                          ->orWhere('id', 'like', $candidateTxId . '%');
                    })->first();
            }

            if (!$targetTx && $currentTenantId) {
                $targetTx = $this->resolveLastRecordedTransaction($conversationId, $currentTenantId);
            }

            if ($targetTx) {
                $isDateChange = (bool) preg_match('/\b(tanggal|tgl|hari\s+ini|sekarang|kemarin)\b/i', $userMessageText)
                    || (bool) preg_match('/(?:diubah|koreksi\s+tanggal)\s+(\d{4}-\d{2}-\d{2})/i', $replyContent);

                $resolvedDate = null;
                if ($isDateChange) {
                    $resolvedDate = $this->resolveTransactionDate($userMessageText, null, $targetTx->transaction_date);
                }

                $resolvedAmount = null;
                if (preg_match('/(?:nominal|harga|sebesar|senilai|jumlah|jadi)\s*(?:sebesar\s+)?(?:rp\.?|idr)?\s*([\d\.,]+(?:\s*(?:ribu|rb|k|juta|jt))?)/i', $userMessageText, $amtM)) {
                    $parsedAmt = $this->parseIndonesianNominal($amtM[1]);
                    if ($parsedAmt > 0) {
                        $resolvedAmount = $parsedAmt;
                    }
                }

                $resolvedDesc = null;
                if (preg_match('/(?:ganti|ubah)\s+(?:nama|deskripsi|keterangan)\s+(?:jadi|menjadi)\s+([a-zA-Z0-9\s]+?)(?:\.|$)/i', $userMessageText, $descM)) {
                    $resolvedDesc = trim($descM[1]);
                }

                if ($resolvedDate || $resolvedAmount || $resolvedDesc) {
                    $updateAction = [
                        'action' => 'update',
                        'transaction_id' => $targetTx->id,
                    ];
                    if ($resolvedDate) {
                        $updateAction['date'] = $resolvedDate;
                    }
                    if ($resolvedAmount) {
                        $updateAction['amount_minor'] = $resolvedAmount;
                    }
                    if ($resolvedDesc) {
                        $updateAction['description'] = $resolvedDesc;
                    }

                    $cleaned = preg_replace('/\[(?:Info Sistem|System Info):\s*(?:Mutasi yang diproses|Processed transactions?).*?\]/is', '', $replyContent);
                    return [[$updateAction], trim($cleaned)];
                }
            }
        }

        // 4. Ekstraksi Format [Info Sistem: Mutasi yang diproses: ...] (Jika model AI menghasilkan string format info sistem teknis)
        if (preg_match('/\[(?:Info Sistem|System Info):\s*(?:Mutasi yang diproses|Processed transactions?):\s*(.*?)(?:\]\s*\.?|$)/is', $replyContent, $infoMatches)) {
            $infoRaw = $infoMatches[1];
            $cleaned = trim(str_replace($infoMatches[0], '', $replyContent));

            $parsedItems = [];
            if (preg_match('/items:\s*(\[\s*\{.*?\}\s*\])/is', $infoRaw, $im)) {
                $rawItemsStr = $im[1];
                $jsonCand = preg_replace('/(?<=\{|\,)\s*([a-zA-Z0-9_]+)\s*:/', '"$1":', $rawItemsStr);
                $jsonCand = preg_replace("/'([^']*)'/", '"$1"', $jsonCand);
                $decodedItems = json_decode($jsonCand, true);
                if (is_array($decodedItems) && !empty($decodedItems)) {
                    $parsedItems = $decodedItems;
                }
            }

            $amountMinor = 0;
            $infoWithoutItems = preg_replace('/items:\s*\[.*?\]/is', '', $infoRaw);
            $infoWithoutItems = preg_replace('/\bid\s*:\s*#?[a-f0-9\-]+/i', '', $infoWithoutItems);
            if (preg_match('/(?:Rp\.?|IDR)\s*([\d\.,]+)/i', $infoWithoutItems, $am)) {
                $amountMinor = (int) preg_replace('/[^\d]/', '', $am[1]);
            } elseif (preg_match('/\b(?:total|amount|nominal)\b[^\d]{0,15}([\d\.,]+)/i', $infoWithoutItems, $am)) {
                $amountMinor = (int) preg_replace('/[^\d]/', '', $am[1]);
            }
            if ($amountMinor <= 0 && !empty($parsedItems)) {
                foreach ($parsedItems as $pit) {
                    $amountMinor += (int) ($pit['total_minor'] ?? (($pit['price_minor'] ?? 0) * ($pit['quantity'] ?? 1)));
                }
            }

            $txDate = $this->resolveTransactionDate($userMessageText, preg_match('/(\d{4}-\d{2}-\d{2})/', $infoRaw, $dm) ? $dm[1] : null);

            $action = 'create';
            if (preg_match('/status:\s*(created|updated|deleted|dicatat|diperbarui|dihapus)/i', $infoRaw, $sm)) {
                $st = strtolower($sm[1]);
                if (in_array($st, ['updated', 'diperbarui'])) $action = 'update';
                elseif (in_array($st, ['deleted', 'dihapus'])) $action = 'delete';
            }

            $txId = null;
            if (preg_match('/ID:\s*#?([a-f0-9\-]+)/i', $infoRaw, $idm)) {
                $txId = trim($idm[1]);
            }

            $description = '';
            $merchantName = null;
            if (preg_match('/\((.*?)(?:,\s*Rp|,\s*\d{4}|,\s*status|$)/i', $infoRaw, $dcm)) {
                $descRaw = trim($dcm[1]);
                if (preg_match('/^(.*?)\s+di\s+(.*?)$/i', $descRaw, $dmm)) {
                    $description = trim($dmm[1]);
                    $candMerchant = trim($dmm[2], '[] ');
                    if (!preg_match('/(?:tidak disebutkan|unknown|none|null|\-)/i', $candMerchant)) {
                        $merchantName = $candMerchant;
                    }
                } else {
                    $description = $descRaw;
                }
            }
            if (empty($description)) {
                $description = 'Pengeluaran via Asisten AI';
            }

            if ($amountMinor > 0) {
                $txAction = [
                    'action' => $action,
                    'type' => 'expense',
                    'description' => $description,
                    'merchant_name' => $merchantName,
                    'amount_minor' => $amountMinor,
                    'date' => $txDate,
                    'category' => null,
                    'items' => $parsedItems,
                ];
                if ($action !== 'create' && $txId && strlen($txId) >= 8) {
                    $txAction['transaction_id'] = $txId;
                }

                return [[$txAction], $cleaned];
            }
        }

        // 5. Ekstraksi Cerdas: Permintaan Eksplisit Pencatatan Transaksi dari Pengguna atau Konfirmasi AI
        $isUserAskingToRecord = !$isNegatedOrQuestion && (bool) preg_match('/\b(masuk(?:in|kan)?|catat(?:kan|in)?|catet(?:in)?|nyatet|tambah(?:kan)?|simpan|input|buatkan\s+mutasi|beli|makan|minum|jajan|belanja|bayar|sarapan|ngopi|kopi|isi\s+bensin|bensin|pertamax|pertalite|solar|parkir|ongkir|pulsa|paket\s+data|listrik|token|obat|gaji|honor|upah|transfer)\b/i', $userMessageText);
        $isAiConfirmingRecord = (bool) preg_match('/\b(catat|mencatat|dicatat|berhasil\s+dicatat|dimasukkan|memasukkan|telah\s+masuk|disimpan|menyimpan|didaftarkan|tersimpan|dibukukan|berhasil\s+disimpan)\b/i', $replyContent);

        if ($isUserAskingToRecord || $isAiConfirmingRecord) {
            // A. Urai item-item transaksi dari teks pesan pengguna
            $userItems = $this->parseUserExpenseItems($userMessageText);

            // B. Ekstraksi nominal & kategori dari balasan konfirmasi AI atau pesan pengguna
            $narrativeAmountMinor = 0;
            if (preg_match('/(?:total\s+(?:sebesar\s+)?|sebesar\s+|senilai\s+)?(?:Rp\.?|IDR)?\s*([\d\.,]+(?:\s*(?:ribu|rb|k|juta|jt))?)\s*(?:tanggal|\btanggal\b|ke\s+kategori|dicatat|dimasukkan|berhasil|tersimpan)/i', $replyContent, $totM)) {
                $narrativeAmountMinor = $this->parseIndonesianNominal($totM[1]);
            }
            if ($narrativeAmountMinor <= 0 && preg_match('/(?:total|sebesar|senilai)\s+(?:Rp\.?|IDR)?\s*([\d\.,]+(?:\s*(?:ribu|rb|k|juta|jt))?)/i', $replyContent, $totM2)) {
                $narrativeAmountMinor = $this->parseIndonesianNominal($totM2[1]);
            }
            if ($narrativeAmountMinor <= 0 && preg_match('/(?:Rp\.?|IDR)\s*([\d\.,]+)/i', $replyContent, $totM3)) {
                $narrativeAmountMinor = (int) preg_replace('/[^\d]/', '', $totM3[1]);
            }
            if ($narrativeAmountMinor <= 0) {
                $narrativeAmountMinor = $this->parseIndonesianNominal($userMessageText);
            }

            $categoryCandidate = null;
            if (preg_match('/kategori\s+([A-Za-z0-9\s&]+?)(?:\.|\,|$|\s+tanggal|\s+sebesar)/i', $replyContent, $catM)) {
                $categoryCandidate = trim($catM[1]);
            }

            $txDate = $this->resolveTransactionDate($userMessageText);

            $merchantCandidate = null;
            if (preg_match('/\bdi\s+([A-Za-z0-9\s]{2,35}?)(?:\s+(?:sebesar|seharga|senilai|\d|rp|\,|$|\.))/i', $userMessageText . ' ' . $replyContent, $umMatch)) {
                $cand = trim($umMatch[1]);
                if (!preg_match('/^(hari|sini|situ|sana|atas|bawah|dalam|luar|kemarin|tadi)$/i', $cand)) {
                    $merchantCandidate = ucwords($cand);
                }
            }

            // Jika user menyebutkan beberapa item belanjaan secara spesifik
            if (!empty($userItems)) {
                $itemsTotal = array_sum(array_column($userItems, 'total_minor'));
                $finalAmount = $narrativeAmountMinor > 0 ? $narrativeAmountMinor : $itemsTotal;

                $itemNames = array_map(fn($it) => $it['item_name'], array_slice($userItems, 0, 3));
                $desc = 'Beli ' . implode(', ', $itemNames);
                if (count($userItems) > 3) {
                    $desc .= ' dan ' . (count($userItems) - 3) . ' item lainnya';
                }

                if (!empty($merchantCandidate) && stripos($desc, $merchantCandidate) === false) {
                    $desc .= " di {$merchantCandidate}";
                }

                $shortTitle = $this->generateShortTransactionSummary($desc, $userMessageText, $merchantCandidate);
                $txAction = [
                    'action' => 'create',
                    'type' => 'expense',
                    'description' => $shortTitle,
                    'notes' => $desc,
                    'merchant_name' => $merchantCandidate,
                    'amount_minor' => $finalAmount,
                    'date' => $txDate,
                    'category' => $categoryCandidate,
                    'items' => $userItems,
                ];

                $cleaned = preg_replace('/\[(?:Info Sistem|System Info):\s*(?:Mutasi yang diproses|Processed transactions?).*?\]/is', '', $replyContent);
                $cleaned = preg_replace('/ID:\s*`?[a-f0-9\-]{8,36}`?\s*(?:\(contoh\s+ID\s+baru\))?\.?/i', '', $cleaned);
                $cleaned = preg_replace('/->\s*`?skipped:[^`\n]+`?\.?/i', '', $cleaned);
                $cleaned = trim(preg_replace('/\n{3,}/', "\n\n", $cleaned));
                if (empty($cleaned) || preg_match('/^Transaksi\s+baru\s+dicatat/i', $cleaned)) {
                    $nominalFormatted = 'Rp ' . number_format($finalAmount, 0, ',', '.');
                    $catStr = $categoryCandidate ?: 'Makan dan Jajan';
                    $cleaned = "Pengeluaran {$shortTitle} sebesar {$nominalFormatted} tanggal {$txDate} dicatat ke kategori {$catStr}.";
                }

                return [[$txAction], trim($cleaned)];
            }

            // Jika rincian item tunggal atau nominal dari pesan user/AI valid
            if ($narrativeAmountMinor > 0) {
                $cleanUserText = trim($userMessageText);
                $cleanUserText = preg_replace('/(?:tolong|segera|mohon)?\s*(?:di)?(?:catat(?:kan|in)?|catet(?:in)?|simpan|masuk(?:in|kan)?|nyatet|input)\s*(?:ya|dong|min|om)?[\.!]?$/i', '', $cleanUserText);
                $cleanUserText = preg_replace('/^(?:tolong|segera|mohon)?\s*(?:di)?(?:catat(?:kan|in)?|catet(?:in)?|simpan|masuk(?:in|kan)?|nyatet|input)\s*/i', '', $cleanUserText);
                $cleanUserText = trim($cleanUserText, " \t\n\r\0\x0B.,;:-");

                $shortTitle = $this->generateShortTransactionSummary($cleanUserText ?: 'Pengeluaran', $userMessageText, $merchantCandidate);
                $isIncome = (bool) preg_match('/(pemasukan|gaji|income|transfer masuk|honor|upah)\b/i', $userMessageText);
                $type = $isIncome ? 'income' : 'expense';

                $txAction = [
                    'action' => 'create',
                    'type' => $type,
                    'description' => $shortTitle,
                    'notes' => $cleanUserText ?: $shortTitle,
                    'merchant_name' => $merchantCandidate,
                    'amount_minor' => $narrativeAmountMinor,
                    'date' => $txDate,
                    'category' => $categoryCandidate,
                    'items' => [
                        [
                            'item_name' => $shortTitle,
                            'quantity' => 1,
                            'price_minor' => $narrativeAmountMinor,
                            'total_minor' => $narrativeAmountMinor,
                            'discount_minor' => 0,
                        ],
                    ],
                ];

                $cleaned = preg_replace('/\[(?:Info Sistem|System Info):\s*(?:Mutasi yang diproses|Processed transactions?).*?\]/is', '', $replyContent);
                return [[$txAction], trim($cleaned)];
            }
        }

            // C. Ekstraksi format list baris item standar ("- Item: Rp XX.XXX")
            // Hanya untuk pesan yang memang meminta pencatatan; daftar transaksi di jawaban informasi tidak boleh disalin jadi mutasi baru.
            $transactions = [];
            if (($isUserAskingToRecord || $isAiConfirmingRecord) && preg_match_all('/^[\s*•-]*([A-Za-z0-9\s\/\(\)]+?)\s*:\s*(?:Rp\.?|IDR)?\s*([\d\.,]+)/mi', $replyContent, $lineMatches, PREG_SET_ORDER)) {
                $isIncome = (bool) preg_match('/(pemasukan|gaji|income|transfer masuk)\b/i', $userMessageText);
                $type = $isIncome ? 'income' : 'expense';

                foreach ($lineMatches as $match) {
                    $itemDesc = trim($match[1]);
                    $rawNominal = $match[2];

                    $descLower = strtolower($itemDesc);
                    if (in_array($descLower, ['total', 'subtotal', 'sisa', 'saldo', 'anggaran', 'total hari ini', 'total pengeluaran', 'total pemasukan', 'catatan'])) {
                        continue;
                    }

                    $nominalDigits = preg_replace('/[^\d]/', '', $rawNominal);
                    $amountMinor = (int) $nominalDigits;

                    if ($amountMinor > 0 && strlen($itemDesc) >= 2) {
                        $shortTitle = $this->generateShortTransactionSummary($itemDesc, $userMessageText);
                        $transactions[] = [
                            'type' => $type,
                            'description' => $shortTitle,
                            'notes' => $itemDesc,
                            'amount_minor' => $amountMinor,
                            'date' => now()->toDateString(),
                            'category' => null,
                        ];
                    }
                }

                if (!empty($transactions)) {
                    $cleaned = preg_replace('/\[(?:Info Sistem|System Info):\s*(?:Mutasi yang diproses|Processed transactions?).*?\]/is', '', $replyContent);
                    return [$transactions, trim($cleaned)];
                }
            }

        $cleaned = preg_replace('/\[(?:Info Sistem|System Info):\s*(?:Mutasi yang diproses|Processed transactions?).*?\]/is', '', $replyContent);
        return [[], trim($cleaned)];
    }

    /**
     * Buang blok aksi transaksi dan penanda sistem dari teks balasan agar tidak tampil mentah.
     */
    protected function stripTransactionActionBlocks(string $replyContent): string
    {
        $cleaned = preg_replace('/```(?:json:transaction_action|transaction_action|json)?\s*[\s\S]*?"(?:action|amount_minor)"[\s\S]*?```/is', '', $replyContent);
        $cleaned = preg_replace('/\[(?:Info Sistem|System Info):\s*(?:Mutasi yang diproses|Processed transactions?).*?\]/is', '', $cleaned);
        $cleaned = preg_replace('/ID:\s*`?[a-f0-9\-]{8,36}`?\s*(?:\(contoh\s+ID\s+baru\))?\.?/i', '', $cleaned);
        $cleaned = preg_replace('/->\s*`?skipped:[^`\n]+`?\.?/i', '', $cleaned);

        return trim($cleaned ?: $replyContent);
    }

    /**
     * Mengekstrak rincian item belanja dan harga dari teks pesan pengguna bahasa Indonesia.
     * Contoh: "Saya tadi makan malam beli rebusan jagung 7rb dan kacang rebus 10rb dan tadi makan siang beli bakso 16rb, nasi putih 8rb, telor dadar dan kentang mustofa 7rb tolong catet ya"
     *
     * @return array<int, array{item_name: string, quantity: int|float, price_minor: int, total_minor: int, discount_minor: int}>
     */
    protected function parseUserExpenseItems(string $text): array
    {
        $text = trim($text);
        if (empty($text)) {
            return [];
        }

        // Hapus penutup umum seperti "tolong catet ya", "tolong catat ya", "catet ya", "masukin ya"
        $cleanedText = preg_replace('/(?:tolong|segera|mohon)?\s*(?:di)?(?:catat|catet|simpan|masuk(?:in|kan)?|nyatet|input)\s*(?:ya|dong|min|om)?[\.!]?$/i', '', $text);
        $cleanedText = trim($cleanedText);

        // Pola item dan nominal dalam bahasa Indonesia:
        // "<nama item> <angka nominal>"
        $pattern = '/(?:(?:dan|serta|sama|\,)\s+)?(?:(?:tadi\s+)?(?:makan\s+(?:siang|malam|pagi)\s+)?(?:beli\s+)?)?([a-zA-Z0-9\s\&\+\-\/\.]{2,80}?)\s+([0-9\.,]+(?:\s*(?:ribu|rb|k|juta|jt))|\b\d{4,8}\b)(?=(?:\s*(?:dan|serta|sama|\,|\.|\;|\btolong\b|\bcatat\b|\bcatet\b|\bya\b|\bbeli\b|\bdi\b|$)))/i';

        $items = [];
        if (preg_match_all($pattern, $cleanedText, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $match) {
                $rawItemName = trim($match[1]);
                $rawNominal = trim($match[2]);

                // Bersihkan stopwords dan penanda percakapan di awal nama item
                $prefixPattern = '/^(?:saya|aku|kami|dan|serta|sama|lalu|juga|tadi|kemarin|barusan|beli|makan|minum|sarapan|jajan|jajanan|siang|malam|pagi)\s+/i';
                while (preg_match($prefixPattern, $rawItemName)) {
                    $rawItemName = preg_replace($prefixPattern, '', $rawItemName);
                }
                $rawItemName = preg_replace('/^(?:beli\s+)/i', '', $rawItemName);
                $rawItemName = preg_replace('/\s+di\s+[a-zA-Z0-9\s]+$/i', '', $rawItemName);
                $rawItemName = trim($rawItemName);

                // Abaikan jika nama item adalah kata keterangan waktu atau umum
                if (in_array(strtolower($rawItemName), ['hari ini', 'kemarin', 'tadi', 'total', 'subtotal', 'uang', 'pengeluaran', 'makan malam', 'makan siang', 'makan pagi'])) {
                    continue;
                }

                $nominal = $this->parseIndonesianNominal($rawNominal);
                if ($nominal > 0 && strlen($rawItemName) >= 2) {
                    $items[] = [
                        'item_name' => ucwords($rawItemName),
                        'quantity' => 1,
                        'price_minor' => $nominal,
                        'total_minor' => $nominal,
                        'discount_minor' => 0,
                    ];
                }
            }
        }

        return $items;
    }

    /**
     * Menghasilkan nama transaksi ringkas (summary / singkatan) untuk field description,
     * seperti "Sarapan", "Makan Siang", "Makan Malam", "Beli Bensin", "Jajan", dll.
     */
    protected function generateShortTransactionSummary(string $rawDescription, string $userMessageText = '', ?string $merchantName = null): string
    {
        $source = strtolower(trim($userMessageText . ' ' . $rawDescription));

        // 1. Pola Waktu Makan & Minum
        if (preg_match('/\b(sarapan|makan\s+pagi)\b/i', $source)) {
            return 'Sarapan';
        }
        if (preg_match('/\bmakan\s+siang\b/i', $source)) {
            return 'Makan Siang';
        }
        if (preg_match('/\bmakan\s+malam\b/i', $source)) {
            return 'Makan Malam';
        }
        if (preg_match('/\b(ngopi|kopi|coffee|cafe)\b/i', $source)) {
            return 'Kopi';
        }
        if (preg_match('/\b(jajan|jajanan|kue|snack|camilan|gorengan)\b/i', $source)) {
            return 'Jajan';
        }

        // 2. Pola Transportasi & Bahan Bakar
        if (preg_match('/\b(bensin|bbm|pertamax|pertalite|solar|biosolar|dexlite|spbu|pom\s+bensin)\b/i', $source)) {
            return 'Beli Bensin';
        }
        if (preg_match('/\b(parkir|ongkir|ongkos|tol|e-toll|etoll|angkot|busway|krl|mrt|lrt|ojek|grab|gojek|maxim)\b/i', $source)) {
            return 'Transportasi';
        }

        // 3. Pola Belanja & Tagihan
        if (preg_match('/\bbelanja\s+bulanan\b/i', $source)) {
            return 'Belanja Bulanan';
        }
        if (preg_match('/\bbelanja\s+mingguan\b/i', $source)) {
            return 'Belanja Mingguan';
        }
        if (preg_match('/\b(belanja|supermarket|minimarket|pasar)\b/i', $source)) {
            return 'Belanja';
        }
        if (preg_match('/\b(obat|apotek|dokter|klinik|rumah\s+sakit|vitamin)\b/i', $source)) {
            return 'Beli Obat';
        }
        if (preg_match('/\b(pulsa|kuota|paket\s+data)\b/i', $source)) {
            return 'Beli Pulsa';
        }
        if (preg_match('/\b(listrik|pln|token)\b/i', $source)) {
            return 'Listrik';
        }
        if (preg_match('/\b(pdam|air)\b/i', $source)) {
            return 'Tagihan Air';
        }
        if (preg_match('/\b(wifi|internet|indihome|biznet|myrepublic)\b/i', $source)) {
            return 'Internet';
        }

        // 4. Pola Pemasukan
        if (preg_match('/\b(gaji|payroll|honor|upah)\b/i', $source)) {
            return 'Gaji';
        }
        if (preg_match('/\b(bonus|insentif|thr)\b/i', $source)) {
            return 'Bonus';
        }
        if (preg_match('/\b(transfer\s+masuk|pemasukan|piutang|kembalian)\b/i', $source)) {
            return 'Pemasukan';
        }

        // 5. Cek jika rawDescription atau pesan user menyebutkan menu makanan spesifik
        if (preg_match('/\bmakan\b/i', $source)) {
            if (preg_match('/(?:makan\s+(?:siang|pagi|malam)?\s*(?:makai|pakai|menu)?\s*)([A-Za-z0-9\s]{2,25}?)(?:\s+(?:sebesar|seharga|senilai|\d|rp|di\b|$))/i', $source, $mDish)) {
                $cand = trim($mDish[1]);
                if (!empty($cand) && mb_strlen($cand) <= 25 && count(explode(' ', $cand)) <= 3) {
                    return ucwords($cand);
                }
            }
            return 'Makan';
        }

        // 6. Jika rawDescription dari AI sudah cukup singkat (<= 3 kata dan <= 25 karakter)
        $cleanDesc = trim($rawDescription);
        if ($merchantName) {
            $cleanDesc = trim(preg_replace('/\s+di\s+' . preg_quote($merchantName, '/') . '/i', '', $cleanDesc));
        }
        $cleanDesc = trim(preg_replace('/^(?:beli|bayar|tadi|pesan|isi)\s+/i', '', $cleanDesc));
        $words = preg_split('/\s+/', $cleanDesc);
        if (!empty($cleanDesc) && count($words) <= 3 && mb_strlen($cleanDesc) <= 25) {
            return ucwords($cleanDesc);
        }

        // 7. Ambil maksimal 2 kata pertama dari cleanDesc
        if (!empty($words) && !empty($words[0])) {
            $shortSlice = array_slice($words, 0, min(2, count($words)));
            return ucwords(implode(' ', $shortSlice));
        }

        return 'Pengeluaran';
    }

    /**
     * Mencari transaksi sasaran yang baru saja dicatat pada percakapan ini
     * atau transaksi mutasi paling baru di ruang kerja (sebagai target update/koreksi).
     */
    protected function resolveLastRecordedTransaction(?string $conversationId, string $tenantId, ?string $description = null): ?FinanceTransaction
    {
        // 1. Cari dari pesan asisten paling baru di percakapan ini yang memiliki metadata recorded_transactions
        if ($conversationId) {
            $lastAssistantWithTx = AiMessage::where('conversation_id', $conversationId)
                ->where('tenant_id', $tenantId)
                ->where('role', 'assistant')
                ->whereNotNull('metadata')
                ->orderBy('created_at', 'desc')
                ->get()
                ->first(function ($msg) {
                    return !empty($msg->metadata['recorded_transactions']);
                });

            if ($lastAssistantWithTx && !empty($lastAssistantWithTx->metadata['recorded_transactions'])) {
                $recentTxs = $lastAssistantWithTx->metadata['recorded_transactions'];
                $lastTxMeta = end($recentTxs);
                if (!empty($lastTxMeta['id'])) {
                    $found = FinanceTransaction::where('tenant_id', $tenantId)->find($lastTxMeta['id']);
                    if ($found) {
                        return $found;
                    }
                }
            }
        }

        // 2. Jika tidak ada di metadata percakapan, cari berdasarkan deskripsi di mutasi terbaru
        if (!empty($description)) {
            $found = FinanceTransaction::where('tenant_id', $tenantId)
                ->where('description', 'like', '%' . trim($description) . '%')
                ->orderBy('created_at', 'desc')
                ->first();
            if ($found) {
                return $found;
            }
        }

        // 3. Fallback: ambil mutasi yang baru saja dibuat dalam 2 jam terakhir di ruang kerja ini
        return FinanceTransaction::where('tenant_id', $tenantId)
            ->where('created_at', '>=', now()->subHours(2))
            ->orderBy('created_at', 'desc')
            ->first();
    }
}
