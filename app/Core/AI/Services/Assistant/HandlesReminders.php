<?php

namespace App\Core\AI\Services\Assistant;



trait HandlesReminders
{
    /**
     * Mengekstrak instruksi penjadwalan tagihan / pengingat baik dari blok JSON
     * (json:reminder_action) maupun dari pola teks pesan pengguna secara heuristik.
     */
    protected function extractReminderActions(string $replyContent, string $userMessageText): array
    {
        // Gerbang tulis deterministik: tanpa permintaan tagihan dari pengguna, blok reminder_action
        // dari balasan AI dibuang agar permintaan transaksi tidak berubah menjadi jadwal tagihan.
        $isReminderScheduleIntent = (bool) preg_match('/\b(?:masuk(?:in|kan)?|jadwal(?:kan)?|tambah(?:kan)?|catat|catet|simpan|buat(?:kan)?|ingatkan)\s+(?:ini\s+)?(?:ke\s+tagihan|tagihan|jadwal\s+tagihan|pengingat)\b/i', $userMessageText)
            || (bool) preg_match('/\b(jadwal(?:kan)?|pengingat)\s+tagihan\b/i', $userMessageText)
            || (bool) preg_match('/\btagihan\b.*?\b(?:setiap|tiap|jatuh\s+tempo|bulanan|mingguan|tahunan)\b/i', $userMessageText)
            || (bool) preg_match('/\btagihan\s+([A-Za-z0-9\s]{2,30}?)\s+(?:sebesar\s+)?(?:rp\.?|idr)?\s*[\d\.,]+(?:\s*(?:ribu|rb|k|juta|jt))?/i', $userMessageText);

        if (!$isReminderScheduleIntent) {
            return [[], $this->stripReminderActionBlocks($replyContent)];
        }

        // 1. Ekstraksi Primer: Blok ```json:reminder_action ... ``` atau ```reminder_action ... ``` atau ```json ... ``` dengan payload reminder
        if (preg_match('/```(?:json:reminder_action|reminder_action|json)?\s*([\s\S]*?)\s*```/i', $replyContent, $fenceMatches)) {
            $codeBlock = trim($fenceMatches[1]);
            if (preg_match('/(\[\s*[\s\S]*\s*\]|\{\s*[\s\S]*\s*\})/s', $codeBlock, $jsonMatches)) {
                $cleanJson = preg_replace('/,\s*([\]\}])/', '$1', trim($jsonMatches[1]));
                $parsed = json_decode($cleanJson, true);
                if (is_array($parsed) && !empty($parsed)) {
                    $firstElement = isset($parsed[0]) ? $parsed[0] : $parsed;
                    $isReminderPayload = isset($firstElement['title'])
                        || isset($firstElement['repeat_interval'])
                        || (isset($firstElement['action']) && in_array(strtolower($firstElement['action']), ['create', 'update', 'delete']) && isset($firstElement['due_date']));
                    if ($isReminderPayload) {
                        $cleaned = trim(str_replace($fenceMatches[0], '', $replyContent));
                        return [isset($parsed['title']) ? [$parsed] : $parsed, trim($cleaned)];
                    }
                }
            }
        }

        // 2. Ekstraksi Sekunder: JSON array/objek tanpa markdown fence
        if (preg_match('/(\[\s*\{[\s\S]*?"title"\s*:[\s\S]*?\}\s*\]|\{\s*[\s\S]*?"title"\s*:[\s\S]*?"(?:amount_minor|due_date|repeat_interval)"[\s\S]*?\})/i', $replyContent, $matches)) {
            $cleanJson = preg_replace('/,\s*([\]\}])/', '$1', trim($matches[1]));
            $parsed = json_decode($cleanJson, true);
            if (is_array($parsed) && !empty($parsed)) {
                $cleaned = trim(str_replace($matches[0], '', $replyContent));
                return [isset($parsed['title']) ? [$parsed] : $parsed, trim($cleaned)];
            }
        }

        // 3. Ekstraksi Heuristik dari kalimat perintah pengguna
        $extracted = $this->extractReminderFromUserText($userMessageText, $replyContent);
        if ($extracted) {
            $cleaned = preg_replace('/```(?:json:reminder_action|reminder_action|json)?\s*[\s\S]*?```/i', '', $replyContent);
            return [[$extracted], trim($cleaned ?: $replyContent)];
        }

        return [[], $this->stripReminderActionBlocks($replyContent)];
    }

    /**
     * Buang blok aksi tagihan agar JSON mentah tidak tampil di balasan chat.
     */
    protected function stripReminderActionBlocks(string $replyContent): string
    {
        if (!(bool) preg_match('/```(?:json:reminder_action|reminder_action)/i', $replyContent)) {
            return $replyContent;
        }

        $cleaned = preg_replace('/```(?:json:reminder_action|reminder_action)[\s\S]*?```/i', '', $replyContent);

        return trim($cleaned ?: $replyContent);
    }

    /**
     * Mengekstrak rincian jadwal tagihan secara heuristik dari kalimat pengguna dan balasan AI.
     */
    protected function extractReminderFromUserText(string $userText, string $replyContent = ''): ?array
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

        if ($amountMinor <= 0) {
            return null;
        }

        // Interval perulangan
        $interval = 'monthly';
        if (preg_match('/\b(sekali|hanya\s+sekali|satu\s+kali)\b/i', $userText)) {
            $interval = 'once';
        } elseif (preg_match('/\b(?:setiap|tiap)\s+minggu\b/i', $userText)) {
            $interval = 'weekly';
        } elseif (preg_match('/\b(?:setiap|tiap)\s+tahun\b/i', $userText)) {
            $interval = 'yearly';
        } elseif (preg_match('/\b(?:setiap|tiap)\s+hari\b/i', $userText)) {
            $interval = 'daily';
        }

        $dueDate = $this->calculateNextDueDate(null, $interval, $userText);

        // Resolusi Nama / Judul Tagihan
        $title = '';
        if (preg_match('/(?:ke\s+tagihan\s*,?\s*|\btagihan\s+:?\s*)([A-Za-z0-9\s\-_]{3,40}?)(?:\s+\d|\s+sebesar|\s+seharga|\s+setiap|\s+tiap|\s+tgl|\s+tanggal|\s+jatuh|\s*$)/i', $userText, $tm)) {
            $candidate = trim($tm[1]);
            if (!empty($candidate)) {
                $title = stripos($candidate, 'tagihan') === false ? 'Tagihan ' . ucwords($candidate) : ucwords($candidate);
            }
        }

        if (empty($title)) {
            if (preg_match('/(?:tagihan\s+jadwal|jadwal\s+tagihan|tagihan)\s+([A-Za-z0-9\s\-_]{3,35}?)(?:\s+sebesar|\s+jatuh|\s+\d|\s*$)/i', $replyContent, $rtm)) {
                $candidate = trim($rtm[1]);
                if (!empty($candidate)) {
                    $title = stripos($candidate, 'tagihan') === false ? 'Tagihan ' . ucwords($candidate) : ucwords($candidate);
                }
            }
        }

        if (empty($title)) {
            if (preg_match('/(?:untuk|buat|jadwal)\s+([A-Za-z0-9\s\-_]{3,35}?)(?:\s+\d|\s+sebesar|\s+seharga|\s+setiap|\s+tiap|\s+tgl|\s+tanggal|\s+jatuh|\s*$)/i', $userText, $tm2)) {
                $candidate = trim($tm2[1]);
                if (!empty($candidate)) {
                    $title = 'Tagihan ' . ucwords($candidate);
                }
            }
        }

        if (empty($title)) {
            $title = 'Tagihan Rutin';
        }

        return [
            'action' => 'create',
            'title' => $title,
            'amount_minor' => $amountMinor,
            'due_date' => $dueDate,
            'repeat_interval' => $interval,
            'description' => trim($userText),
        ];
    }

    /**
     * Menghitung tanggal jatuh tempo terdekat berikutnya dari hari ini berdasarkan interval dan teks pengguna.
     */
    protected function calculateNextDueDate(?string $dueDateStr, string $interval, string $userText): string
    {
        if (!empty($dueDateStr) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dueDateStr)) {
            return $dueDateStr;
        }

        $today = now();

        // Pola "setiap tanggal X" atau "tiap tanggal X" atau "tgl X"
        if (preg_match('/(?:tanggal|tgl)\s*(\d{1,2})/i', $userText, $m)) {
            $day = (int) $m[1];
            if ($day >= 1 && $day <= 31) {
                if ($day >= $today->day) {
                    try {
                        return $today->copy()->day($day)->toDateString();
                    } catch (\Throwable) {
                        return $today->copy()->endOfMonth()->toDateString();
                    }
                } else {
                    try {
                        return $today->copy()->addMonthNoOverflow()->day($day)->toDateString();
                    } catch (\Throwable) {
                        return $today->copy()->addMonthNoOverflow()->endOfMonth()->toDateString();
                    }
                }
            }
        }

        if (preg_match('/\bbesok\b/i', $userText)) {
            return $today->copy()->addDay()->toDateString();
        }

        if (preg_match('/\bminggu\s+depan\b/i', $userText)) {
            return $today->copy()->addWeek()->toDateString();
        }

        if (preg_match('/\bbulan\s+depan\b/i', $userText)) {
            return $today->copy()->addMonthNoOverflow()->toDateString();
        }

        return match ($interval) {
            'weekly' => $today->copy()->addWeek()->toDateString(),
            'yearly' => $today->copy()->addYear()->toDateString(),
            'daily' => $today->copy()->addDay()->toDateString(),
            default => $today->copy()->addMonthNoOverflow()->toDateString(),
        };
    }
}
