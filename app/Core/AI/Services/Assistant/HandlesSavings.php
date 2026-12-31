<?php

namespace App\Core\AI\Services\Assistant;



trait HandlesSavings
{
    /**
     * Mengekstrak instruksi pengelolaan tabungan baik dari blok JSON (json:savings_action)
     * maupun dari pola teks pesan pengguna secara heuristik.
     */
    protected function extractSavingsActions(string $replyContent, string $userMessageText): array
    {
        // Gerbang tulis deterministik: balasan AI tidak pernah menjadi dasar mengubah tabungan.
        // Tanpa kata perintah tabungan dari pengguna, seluruh blok savings_action dibuang agar
        // permintaan transaksi biasa tidak berubah menjadi pembuatan pos tabungan.
        $hasSavingsIntent = $this->hasSavingsIntent($userMessageText);
        if (!$hasSavingsIntent) {
            return [[], $this->stripSavingsActionBlocks($replyContent)];
        }

        // 1. Ekstraksi Primer: Blok ```json:savings_action ... ``` atau ```savings_action ... ``` atau ```json ... ``` dengan payload savings
        if (preg_match('/```(?:json:savings_action|savings_action|json)?\s*([\s\S]*?)\s*```/i', $replyContent, $fenceMatches)) {
            $codeBlock = trim($fenceMatches[1]);
            if (preg_match('/(\[\s*[\s\S]*\s*\]|\{\s*[\s\S]*\s*\})/s', $codeBlock, $jsonMatches)) {
                $cleanJson = preg_replace('/,\s*([\]\}])/', '$1', trim($jsonMatches[1]));
                $parsed = json_decode($cleanJson, true);
                if (is_array($parsed) && !empty($parsed)) {
                    $firstElement = isset($parsed[0]) ? $parsed[0] : $parsed;
                    $isSavingsPayload = isset($firstElement['name'])
                        || isset($firstElement['target_amount_minor'])
                        || (isset($firstElement['action']) && in_array(strtolower($firstElement['action']), ['create', 'deposit', 'withdraw', 'delete']));
                    if ($isSavingsPayload) {
                        $cleaned = trim(str_replace($fenceMatches[0], '', $replyContent));
                        return [isset($parsed['name']) ? [$parsed] : $parsed, trim($cleaned)];
                    }
                }
            }
        }

        // 2. Ekstraksi Sekunder: JSON array/objek tanpa markdown fence
        if (preg_match('/(\[\s*\{[\s\S]*?"name"\s*:[\s\S]*?\}\s*\]|\{\s*[\s\S]*?"name"\s*:[\s\S]*?"(?:target_amount_minor|amount_minor|action)"[\s\S]*?\})/i', $replyContent, $matches)) {
            $cleanJson = preg_replace('/,\s*([\]\}])/', '$1', trim($matches[1]));
            $parsed = json_decode($cleanJson, true);
            if (is_array($parsed) && !empty($parsed)) {
                $cleaned = trim(str_replace($matches[0], '', $replyContent));
                return [isset($parsed['name']) ? [$parsed] : $parsed, trim($cleaned)];
            }
        }

        // 3. Ekstraksi Heuristik hanya dari kalimat perintah pengguna
        if ($hasSavingsIntent) {
            $extracted = $this->extractSavingsFromUserText($userMessageText, $replyContent);
            if ($extracted) {
                $cleaned = preg_replace('/```(?:json:savings_action|savings_action|json)?\s*[\s\S]*?```/i', '', $replyContent);
                return [[$extracted], trim($cleaned ?: $replyContent)];
            }
        }

        return [[], $this->stripSavingsActionBlocks($replyContent)];
    }

    /**
     * Apakah pesan pengguna benar-benar meminta pengelolaan tabungan.
     */
    protected function hasSavingsIntent(string $userMessageText): bool
    {
        return (bool) preg_match('/\b(?:buat(?:kan)?|tambah(?:kan)?|bikin|pos)\s+(?:target\s+)?tabungan\b/i', $userMessageText)
            || (bool) preg_match('/\b(?:nabung|menabung|setor|setorkan|tabung|simpan)\s+.*?\b(?:ke|untuk|buat|di)\s+(?:tabungan|pos\s+tabungan)\b/i', $userMessageText)
            || (bool) preg_match('/\b(?:nabung|menabung|tabung)\s+(?:sebesar\s+)?(?:rp\.?|idr)?\s*[\d\.,]+(?:\s*(?:ribu|rb|k|juta|jt))?/i', $userMessageText)
            || (bool) preg_match('/\b(?:tarik|ambil)\s+.*?dari\s+tabungan\b/i', $userMessageText)
            || (bool) preg_match('/\b(?:hapus|batalkan)\s+(?:target\s+)?tabungan\b/i', $userMessageText);
    }

    /**
     * Buang blok aksi tabungan agar JSON mentah tidak tampil di balasan chat.
     */
    protected function stripSavingsActionBlocks(string $replyContent): string
    {
        if (!$this->looksLikeSavingsActionBlock($replyContent)) {
            return $replyContent;
        }

        $cleaned = preg_replace('/```(?:json:savings_action|savings_action)[\s\S]*?```/i', '', $replyContent);
        $cleaned = preg_replace('/```json\s*[\s\S]*?"(?:target_amount_minor|savings_id)"[\s\S]*?```/is', '', $cleaned);

        return trim($cleaned ?: $replyContent);
    }

    private function looksLikeSavingsActionBlock(string $replyContent): bool
    {
        return (bool) preg_match('/```(?:json:savings_action|savings_action)/i', $replyContent)
            || (bool) preg_match('/```json\s*[\s\S]*?"(?:target_amount_minor|savings_id)"/is', $replyContent);
    }

    /**
     * Mengekstrak rincian aksi tabungan secara heuristik dari teks pengguna dan balasan AI.
     */
    protected function extractSavingsFromUserText(string $userText, string $replyContent = ''): ?array
    {
        $amountMinor = 0;
        $combinedText = $userText . ' ' . $replyContent;

        // Cari nominal uang terverifikasi: nominal dengan embel-embel Rp, rb, ribu, k, juta, jt, atau bilangan bulat >= 1000
        if (preg_match_all('/(?:(?:rp\.?|idr)\s*([\d\.,]+(?:\s*(?:ribu|rb|k|juta|jt))?)|([\d\.,]+)\s*(?:ribu|rb|k|juta|jt)|\b(\d{4,9})\b)/i', $combinedText, $allMatches, PREG_SET_ORDER)) {
            $candidates = [];
            foreach ($allMatches as $m) {
                $rawStr = !empty($m[1]) ? $m[1] : (!empty($m[2]) ? $m[0] : $m[3]);
                $val = $this->parseIndonesianNominal($rawStr);
                if ($val >= 1000) {
                    $candidates[] = $val;
                }
            }
            if (!empty($candidates)) {
                $amountMinor = max($candidates);
            }
        }

        // Deteksi Aksi
        $action = 'create';
        if (preg_match('/\b(?:nabung|menabung|setor|setorkan|masuk(?:in|kan)?|simpan|isi)\b/i', $userText)) {
            $action = 'deposit';
        } elseif (preg_match('/\b(?:tarik|ambil)\b/i', $userText)) {
            $action = 'withdraw';
        } elseif (preg_match('/\b(?:hapus|batalkan)\b/i', $userText)) {
            $action = 'delete';
        }

        // Resolusi Nama Tabungan
        $name = '';
        if (preg_match('/(?:ke\s+tabungan|dari\s+tabungan|target\s+tabungan|pos\s+tabungan|untuk\s+tabungan|di\s+tabungan|tabungan)\s+([A-Za-z0-9\s\-_]{3,40}?)(?:\s+\d|\s+sebesar|\s+seharga|\s+target|\s*$)/i', $userText, $nm)) {
            $candidate = trim($nm[1]);
            if (!empty($candidate)) {
                $name = ucwords($candidate);
            }
        }

        if (empty($name)) {
            if (preg_match('/(?:pos\s+tabungan|target\s+tabungan|tabungan)\s+[\'"]?([A-Za-z0-9\s\-_]{3,35}?)[\'"]?(?:\s+sebesar|\s+telah|\s+berhasil|\s*$)/i', $replyContent, $rnm)) {
                $candidate = trim($rnm[1]);
                if (!empty($candidate)) {
                    $name = ucwords($candidate);
                }
            }
        }

        if (empty($name)) {
            if (preg_match('/(?:buat|target|pos)\s+tabungan\s+([A-Za-z0-9\s\-_]{3,35})/i', $userText, $nm2)) {
                $name = ucwords(trim($nm2[1]));
            }
        }

        if (empty($name)) {
            $name = 'Tabungan Impian';
        }

        // Deteksi target date jika ada (misal "target 31 Desember 2026", "target tanggal 2026-12-31")
        $targetDate = null;
        if (preg_match('/target\s+(?:tanggal\s+)?(\d{4}-\d{2}-\d{2})/i', $userText, $dm)) {
            $targetDate = $dm[1];
        } elseif (preg_match('/target\s+(?:tanggal\s+)?(\d{1,2}\s+[A-Za-z]+\s+\d{4})/i', $userText, $dm2)) {
            try {
                $targetDate = \Carbon\Carbon::parse($dm2[1])->toDateString();
            } catch (\Throwable) {}
        }

        if ($action === 'create') {
            return [
                'action' => 'create',
                'name' => $name,
                'target_amount_minor' => max(0, $amountMinor),
                'current_amount_minor' => 0,
                'target_date' => $targetDate,
                'notes' => trim($userText),
            ];
        }

        if ($action === 'deposit') {
            return [
                'action' => 'deposit',
                'name' => $name,
                'amount_minor' => $amountMinor,
                'notes' => trim($userText),
            ];
        }

        if ($action === 'withdraw') {
            return [
                'action' => 'withdraw',
                'name' => $name,
                'amount_minor' => $amountMinor,
                'notes' => trim($userText),
            ];
        }

        return [
            'action' => 'delete',
            'name' => $name,
        ];
    }
}
