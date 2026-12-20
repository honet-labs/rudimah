<?php

namespace App\Modules\Pekan\Services;

use App\Core\Tenancy\TenantContext;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

class AttachmentUploadService
{
    private const ALLOWED_EXTENSIONS = ['jpg', 'jpeg', 'png', 'webp', 'gif', 'pdf'];

    /**
     * Simpan lampiran ke storage privat ber-prefix tenant, bukan ke public webroot.
     *
     * @param UploadedFile[] $files
     * @param string $folder 'transactions' | 'reminders' | 'savings' | 'receipts'
     * @return array
     */
    public function uploadMultiple(array $files, string $folder = 'attachments'): array
    {
        $tenant = TenantContext::get();
        if (!$tenant) {
            throw new \RuntimeException('Konteks ruang belum aktif.');
        }

        $targetDir = storage_path("app/private/tenants/{$tenant->id}/uploads/{$folder}");
        File::ensureDirectoryExists($targetDir, 0750, true);

        $uploaded = [];

        foreach ($files as $file) {
            if (!$file instanceof UploadedFile) {
                throw new \RuntimeException('Berkas lampiran tidak valid. Silakan pilih ulang gambar.');
            }

            if (!$file->isValid()) {
                throw new \RuntimeException('Unggahan lampiran gagal atau terputus. Periksa koneksi lalu coba lagi.');
            }

            // Kamera mobile kadang mengirim nama tanpa ekstensi. Gunakan MIME terdeteksi.
            $ext = strtolower($file->guessExtension() ?: $file->getClientOriginalExtension());
            if (!in_array($ext, self::ALLOWED_EXTENSIONS, true)) {
                // Jangan pernah membuang lampiran secara diam-diam: pengguna harus tahu berkasnya tidak tersimpan.
                throw new \RuntimeException('Format lampiran "' . $file->getClientOriginalName() . '" tidak didukung. Gunakan JPG, PNG, WEBP, GIF, atau PDF.');
            }

            $uuid = (string) Str::uuid();
            $filename = "{$uuid}.{$ext}";
            $destination = "{$targetDir}/{$filename}";

            try {
                // Jangan memindahkan temp file: OCR dan request masih membutuhkannya.
                if (!copy($file->getRealPath(), $destination)) {
                    throw new \RuntimeException('Gagal menyalin lampiran.');
                }
                @chmod($destination, 0640);

                $uploaded[] = [
                    'id' => $uuid,
                    'name' => $file->getClientOriginalName(),
                    'url' => "/t/{$tenant->slug}/files/{$folder}/{$filename}",
                    'size' => filesize($destination) ?: 0,
                    'created_at' => now()->toIso8601String(),
                ];
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning("[AttachmentUploadService] Gagal menyimpan lampiran {$filename}: " . $e->getMessage());
                throw new \RuntimeException('Lampiran belum tersimpan. Silakan coba unggah kembali.', 0, $e);
            }
        }

        return $uploaded;
    }

    /**
     * Hapus lampiran privat. URL legacy /uploads/... tetap ditangani agar data lama bisa dibersihkan.
     */
    public function deleteFile(?string $url): void
    {
        if (empty($url)) {
            return;
        }

        // Segmen URL tidak boleh berisi '..' atau karakter path: cegah hapus berkas di luar folder lampiran.
        $safeSegment = fn (string $segment): bool => (bool) preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*$/', $segment)
            && !str_contains($segment, '..');
        $folders = ['transactions', 'reminders', 'savings', 'receipts', 'attachments'];

        if (preg_match('#^/uploads/([^/]+)/([^/]+)$#', $url, $matches)) {
            if (!in_array($matches[1], $folders, true) || !$safeSegment($matches[2])) {
                return;
            }
            $legacyPath = public_path("uploads/{$matches[1]}/{$matches[2]}");
            if (is_file($legacyPath)) {
                @unlink($legacyPath);
            }
            return;
        }

        if (!preg_match('#^/t/[^/]+/files/([^/]+)/([^/]+)$#', $url, $matches)
            || !in_array($matches[1], $folders, true) || !$safeSegment($matches[2])) {
            return;
        }

        $tenantId = TenantContext::id();
        if (!$tenantId) {
            return;
        }

        $path = storage_path("app/private/tenants/{$tenantId}/uploads/{$matches[1]}/{$matches[2]}");
        if (is_file($path)) {
            @unlink($path);
        }
    }
}
