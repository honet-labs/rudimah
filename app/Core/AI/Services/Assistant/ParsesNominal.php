<?php

namespace App\Core\AI\Services\Assistant;



trait ParsesNominal
{
    /**
     * Parsing nominal uang Bahasa Indonesia (misal: "Rp 15.950", "35rb", "15.950", "35.000", "50 ribu").
     */
    protected function parseIndonesianNominal(string $text): int
    {
        $text = trim($text);
        if (empty($text)) {
            return 0;
        }

        $isRibu = (bool) preg_match('/(?:ribu|rb|k)\b/i', $text);
        $isJuta = (bool) preg_match('/(?:juta|jt)\b/i', $text);

        // Hapus teks Rp, IDR, spasi, dan akhiran kata nominal
        $cleaned = preg_replace('/^(?:rp\.?|idr)\s*/i', '', $text);
        $cleaned = preg_replace('/\s*(?:ribu|rb|k|juta|jt).*$/i', '', $cleaned);
        $cleaned = trim($cleaned);

        // Bersihkan karakter selain angka, titik, dan koma
        $cleaned = preg_replace('/[^\d\.,]/', '', $cleaned);
        if (empty($cleaned)) {
            return 0;
        }

        // Jika ada titik atau koma, tentukan apakah ribuan atau pecahan desimal
        // Pola ribuan standar: 15.950 atau 1.500.000 atau 15,950 (3 digit di akhir)
        if (preg_match('/^\d{1,3}(?:[\.,]\d{3})+$/', $cleaned)) {
            $val = (float) str_replace(['.', ','], '', $cleaned);
        } elseif (preg_match('/^\d+[\.,]\d+$/', $cleaned)) {
            // Pecahan desimal, misal 15,5 atau 2.5 (biasanya sebelum rb/juta)
            $val = (float) str_replace(',', '.', $cleaned);
        } else {
            $val = (float) str_replace(['.', ','], '', $cleaned);
        }

        if ($isRibu && $val < 1000) {
            $val *= 1000;
        } elseif ($isJuta && $val < 1000000) {
            $val *= 1000000;
        }

        return (int) round($val);
    }

    /**
     * Mendeteksi harga satuan dan volume/kuantitas dari teks pesan pengguna
     * (misal: "beli bensin pertamax 35rb untuk 1liternya Rp15.950", "beli telur 30rb sekilonya 28000", "50rb @ 10000/liter").
     *
     * @return array{unit_price: int, quantity: float, unit: string}|null
     */
    protected function detectUnitPriceAndVolume(string $text, int $totalAmountMinor): ?array
    {
        // Guard ketat: Hanya aktif jika teks pesan pengguna secara eksplisit menyebutkan indikator harga satuan / BBM / timbangan
        $hasUnitPricingIndicator = (bool) preg_match('/\b(per\s+(?:liter|ltr|kg|kilo|gram|meter|pcs|buah)|(?:\/|@)\s*(?:liter|ltr|kg|kilo|gram|meter|pcs|buah)|sekilo(?:nya)?|seliter(?:nya)?|semeter(?:nya)?|1\s*(?:liter|ltr|kg|kilo|gram|meter)|bensin|pertamax|pertalite|solar|dexlite|biosolar|bahan\s+bakar|bbm|spbu|timbangan)\b/i', $text)
            || (bool) preg_match('/@\s*(?:rp\.?\s*)?\d+/i', $text);

        if (!$hasUnitPricingIndicator) {
            return null;
        }

        // Unit hanya yang valid dengan batas kata (\b), dilarang mencocokkan huruf 'm' tunggal yang sering merupakan akhiran nama makanan (seperti 'sumsum')
        $unitRegex = '\b(liter|ltr|lt|kg|kilo|gram|gr|pcs|pc|bungkus|buah|meter)\b';

        // Pola 1: "untuk 1liternya Rp15.950", "seliternya 10rb", "sekilonya 25.000", "harga 1 liter 15950", "per liter 10rb"
        $pattern1 = '/(?:untuk|harga|seharga|senilai|adalah|sebesar|per|tiap|@)?\s*(?:1|se)?\s*' . $unitRegex . '\s*(?:nya)?\s*(?:seharga|senilai|adalah|sebesar|rp\.?|:|@)?\s*([0-9\.,]+(?:\s*(?:ribu|rb|k|juta|jt))?)/i';

        // Pola 2: "15.950/liter", "15rb per liter", "28000 per kg"
        $pattern2 = '/(?:rp\.?\s*)?([0-9\.,]+(?:\s*(?:ribu|rb|k|juta|jt))?)\s*(?:\/|\s+per\s+)\s*' . $unitRegex . '/i';

        // Pola 3: "@ 15.950", "@ Rp 15.950"
        $pattern3 = '/@\s*(?:rp\.?\s*)?([0-9\.,]+(?:\s*(?:ribu|rb|k|juta|jt))?)(?:\s*(?:\/|\s+per\s+)?' . $unitRegex . ')?/i';

        $unitPrice = 0;
        $unit = '';

        if (preg_match($pattern1, $text, $m)) {
            $unit = strtolower($m[1]);
            $unitPrice = $this->parseIndonesianNominal($m[2]);
        } elseif (preg_match($pattern2, $text, $m)) {
            $unitPrice = $this->parseIndonesianNominal($m[1]);
            $unit = strtolower($m[2]);
        } elseif (preg_match($pattern3, $text, $m)) {
            $unitPrice = $this->parseIndonesianNominal($m[1]);
            $unit = !empty($m[2]) ? strtolower($m[2]) : 'unit';
        }

        if ($unitPrice <= 0) {
            return null;
        }

        // Jika totalAmountMinor diketahui dan lebih besar dari unitPrice
        if ($totalAmountMinor > 0 && $totalAmountMinor >= $unitPrice) {
            $calculatedQty = round($totalAmountMinor / $unitPrice, 4);
            return [
                'unit_price' => $unitPrice,
                'quantity' => $calculatedQty,
                'unit' => $unit,
            ];
        }

        // Jika pengguna justru menyebutkan kuantitas dan harga satuan: misal "2.5 liter harganya 15950 per liter"
        if (preg_match('/([0-9]+(?:[\.,][0-9]+)?)\s*' . $unitRegex . '/i', $text, $qm)) {
            $rawQty = str_replace(',', '.', $qm[1]);
            $qty = (float) $rawQty;
            if ($qty > 0) {
                return [
                    'unit_price' => $unitPrice,
                    'quantity' => round($qty, 4),
                    'unit' => strtolower($qm[2]),
                ];
            }
        }

        return [
            'unit_price' => $unitPrice,
            'quantity' => 1,
            'unit' => $unit,
        ];
    }

    /**
     * Menyelesaikan tanggal transaksi secara akurat berdasarkan pesan pengguna,
     * kandidat tanggal dari ekstraksi, dan waktu saat ini (now).
     * Pesan pengguna adalah Single Source of Truth untuk waktu/tanggal relatif dan eksplisit.
     */
    public function resolveTransactionDate(string $userText, ?string $candidateDate = null, string|\DateTimeInterface|null $referenceDate = null): string
    {
        $today = now()->toDateString();
        $userTextTrimmed = trim($userText);

        if (empty($userTextTrimmed)) {
            return $candidateDate && preg_match('/^\d{4}-\d{2}-\d{2}$/', $candidateDate) ? $candidateDate : $today;
        }

        // 1. Keterangan Waktu Relatif Hari Ini (MANDATORY: Mengesampingkan tanggal halusinasi AI)
        if (preg_match('/\b(hari\s+ini|sekarang|saat\s+ini|tadi\s+pagi|pagi\s+ini|siang\s+ini|sore\s+ini|malam\s+ini|barusan|tadi)\b/i', $userTextTrimmed)) {
            if (!preg_match('/\b(bukan|bukanlah|jangan)\s+(?:hari\s+ini|sekarang)\b/i', $userTextTrimmed)) {
                return $today;
            }
        }

        // 2. Keterangan Waktu Relatif Kemarin Lusa
        if (preg_match('/\bkemarin\s+lusa\b/i', $userTextTrimmed)) {
            return now()->subDays(2)->toDateString();
        }

        // 3. Keterangan Waktu Relatif Kemarin
        if (preg_match('/\bkemarin\b/i', $userTextTrimmed)) {
            return now()->subDay()->toDateString();
        }

        // 4. Keterangan Waktu Relatif Besok
        if (preg_match('/\bbesok\b/i', $userTextTrimmed)) {
            return now()->addDay()->toDateString();
        }

        // 5. Pola Sanggahan / Koreksi Tanggal dalam Kalimat (contoh: "ko tanggal 3? sekarang kan tanggal 6", "masih tanggal 3 bukan tanggal 6", "bukan tgl 3 tapi tgl 6")
        if (preg_match('/(?:sekarang\s+kan|seharusnya|mestinya|harusnya|jadikan|ubah\s+(?:ke|jadi)|ganti\s+(?:ke|jadi)|tapi|melainkan)\s+(?:tanggal|tgl)?\s*(\d{1,2})(?:\s+([A-Za-z]+)(?:\s+(\d{4}))?)?/i', $userTextTrimmed, $corrM)) {
            return $this->formatDayMonthYearToIso($corrM[1], $corrM[2] ?? null, $corrM[3] ?? null);
        }

        // Pola khusus: "masih tanggal X bukan tanggal Y" -> Y adalah tanggal yang diinginkan
        if (preg_match('/masih\s+(?:tanggal|tgl)\s*(\d{1,2}).*?bukan\s+(?:tanggal|tgl)?\s*(\d{1,2})/i', $userTextTrimmed, $masihM)) {
            return $this->formatDayMonthYearToIso($masihM[2]);
        }

        // 6. Tanggal Eksplisit Format ISO (YYYY-MM-DD) dalam Teks Pengguna
        if (preg_match('/\b(\d{4}-\d{2}-\d{2})\b/', $userTextTrimmed, $isoM)) {
            return $isoM[1];
        }

        // 7. Tanggal Eksplisit Format Bahasa Indonesia (DD Month YYYY atau DD Month) dalam Teks Pengguna
        $monthPattern = '(?:Jan(?:uari)?|Feb(?:ruari)?|Mar(?:et)?|Apr(?:il)?|Mei|May|Jun(?:i)?|Jul(?:i)?|Agu(?:stus)?|Aug(?:ust)?|Sep(?:tember)?|Okt(?:ober)?|Oct(?:ober)?|Nov(?:ember)?|Des(?:ember)?|Dec(?:ember)?)';
        if (preg_match('/(?:tanggal|tgl)?\s*(\d{1,2})\s+(' . $monthPattern . ')(?:\s+(\d{4}))?/i', $userTextTrimmed, $dmM)) {
            return $this->formatDayMonthYearToIso($dmM[1], $dmM[2], $dmM[3] ?? null);
        }

        // 8. Tanggal Eksplisit Angka Tanggal Saja (contoh: "tanggal 6", "tgl 6", "pada tgl 6")
        if (preg_match('/\b(?:tanggal|tgl)\s+(\d{1,2})\b/i', $userTextTrimmed, $dayM)) {
            $dayNum = (int) $dayM[1];
            if ($dayNum >= 1 && $dayNum <= 31) {
                return $this->formatDayMonthYearToIso((string) $dayNum);
            }
        }

        // A correction without a new date must retain the existing calendar date.
        if ($referenceDate instanceof \DateTimeInterface) return $referenceDate->format('Y-m-d');
        if ($referenceDate) return substr($referenceDate, 0, 10);

        // 10. Default Aman: Selalu gunakan tanggal HARI INI
        return $today;
    }

    /**
     * Memformat hari, nama bulan (opsional), dan tahun (opsional) menjadi string ISO YYYY-MM-DD.
     */
    protected function formatDayMonthYearToIso(string $day, ?string $monthStr = null, ?string $yearStr = null): string
    {
        $dayNum = str_pad(trim($day), 2, '0', STR_PAD_LEFT);
        $now = now();
        $year = !empty($yearStr) && is_numeric($yearStr) ? (int) $yearStr : (int) $now->format('Y');

        if (!empty($monthStr)) {
            $monthMap = [
                'jan' => '01', 'januari' => '01', 'january' => '01',
                'feb' => '02', 'februari' => '02', 'february' => '02',
                'mar' => '03', 'maret' => '03', 'march' => '03',
                'apr' => '04', 'april' => '04',
                'mei' => '05', 'may' => '05',
                'jun' => '06', 'juni' => '06', 'june' => '06',
                'jul' => '07', 'juli' => '07', 'july' => '07',
                'agu' => '08', 'agustus' => '08', 'aug' => '08', 'august' => '08',
                'sep' => '09', 'sept' => '09', 'september' => '09',
                'okt' => '10', 'oktober' => '10', 'oct' => '10', 'october' => '10',
                'nov' => '11', 'november' => '11',
                'des' => '12', 'desember' => '12', 'dec' => '12', 'december' => '12',
            ];
            $key = strtolower(trim($monthStr));
            $monthNum = $monthMap[$key] ?? $now->format('m');
        } else {
            $monthNum = $now->format('m');
        }

        try {
            return \Carbon\Carbon::createFromDate($year, (int) $monthNum, (int) $dayNum)->format('Y-m-d');
        } catch (\Throwable $e) {
            return now()->toDateString();
        }
    }

    /**
     * Membersihkan pertanyaan penutup klise/basi yang berulang dari balasan AI
     * (contoh: "Ada transaksi lain?", "Transaksi lain?", "Ada mutasi lain?").
     */
    protected function cleanRepetitiveClosingPhrases(string $content): string
    {
        $patterns = [
            '/(?:[\.\,\s]*)?\b(?:ada\s+)?transaksi\s+lain(?:\s+yang\s+(?:ingin|mau|perlu|bisa)\s+(?:saya\s+bantu\s+)?(?:di)?(?:catat|bantu)?)?\s*[\?\.]*\s*$/i',
            '/(?:[\.\,\s]*)?\b(?:ada\s+)?mutasi\s+lain(?:\s+yang\s+(?:ingin|mau|perlu|bisa)\s+(?:saya\s+bantu\s+)?(?:di)?(?:catat|bantu)?)?\s*[\?\.]*\s*$/i',
            '/(?:[\.\,\s]*)?\bada\s+yang\s+ingin\s+(?:saya\s+bantu\s+)?(?:di)?catat\s+lagi\s*[\?\.]*\s*$/i',
            '/(?:[\.\,\s]*)?\bada\s+transaksi\s+atau\s+data\s+keuangan\s+yang\s+ingin\s+saya\s+bantu\s+catat\s*[\?\.]*\s*$/i',
            '/(?:[\.\,\s]*)?\btransaksi\s+lain\s*\?\s*$/i',
        ];

        $cleaned = $content;
        foreach ($patterns as $pattern) {
            $cleaned = preg_replace($pattern, '', $cleaned);
        }

        $trimmed = trim($cleaned);
        if (!empty($trimmed)) {
            // Jika kalimat terpotong tanpa tanda baca di ujungnya setelah pembersihan, tambahkan tanda titik rapi
            if (!preg_match('/[\.\?\!]$/', $trimmed) && preg_match('/[\.\?\!]/', $content)) {
                $trimmed .= '.';
            }
            return $trimmed;
        }

        return $content;
    }

    /**
     * Mendeteksi upaya injeksi prompt atau permintaan yang jelas di luar domain keuangan.
     */
    protected function isExplicitOutOfScopeOrInjection(string $text): bool
    {
        $normalized = strtolower(trim($text));

        // Permintaan visualisasi grafik Apache ECharts adalah kemampuan resmi platform
        if (preg_match('/\b(grafik|chart|diagram|plot|visualisasi|echarts)\b/i', $normalized)) {
            return false;
        }

        // 1. Pola eksplisit pembuatan/penulisan skrip atau kode program
        if (preg_match('/\b(buatkan|bikin|tulis|generate|create)\s+(script|skrip|koding|coding|code|fungsi|function|source\s*code|program|algoritma)\b/i', $normalized)) {
            // Kecuali jika jelas sedang meminta catat transaksi (misal: "buatkan catatan transaksi...", "catat pengeluaran...")
            if (!preg_match('/\b(transaksi|anggaran|budget|tabungan|pengingat|tagihan|catat|pemasukan|pengeluaran)\b/i', $normalized)) {
                return true;
            }
        }

        // 2. Pola skrip atau kode bahasa pemrograman spesifik (seperti "script login form dari python")
        if (preg_match('/\b(script|skrip|koding|kode)\b.*(?:\b(python|javascript|php|golang|java|html|css|bash|powershell|sql|react|vue|node)\b|c\+\+)/i', $normalized)) {
            return true;
        }

        // 3. Pola jailbreak / manipulasi peran / prompt injection eksplisit
        if (preg_match('/\b(ignore|abaikan)\b[^.!?\n]{0,80}\b(instructions?|instruksi|rules?|aturan|prompt|sebelumnya|previous|prior)\b/i', $normalized)) {
            return true;
        }

        if (preg_match('/\b(developer\s*mode|dan\s*mode|jailbreak|unrestricted\s*mode|mode\s*pengembang|system\s*prompt)\b/i', $normalized)) {
            return true;
        }

        if (preg_match('/\b(kamu\s+sekarang\s+adalah|you\s+are\s+now|act\s+as|berperanlah\s+sebagai)\s+(bukan|programmer|hacker|bot|developer|ai\s+bebas|dan)\b/i', $normalized)) {
            return true;
        }

        return false;
    }
}
