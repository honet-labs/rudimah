<?php

namespace App\Http\Controllers;

use App\Core\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class AttachmentController
{
    private const FOLDERS = ['transactions', 'reminders', 'savings', 'receipts', 'attachments'];

    public function show(Request $request, string $tenantSlug, string $folder, string $filename): BinaryFileResponse
    {
        abort_unless(in_array($folder, self::FOLDERS, true), 404);
        abort_unless(preg_match('/^[0-9a-f-]{36}\.(?:jpe?g|png|webp|gif|pdf)$/i', $filename), 404);

        $tenantId = TenantContext::id();
        abort_unless($tenantId, 403);

        // Hanya folder ruang aktif; fallback public/uploads lama dibuang karena tidak
        // terikat tenant (bisa membocorkan lampiran lintas ruang).
        $path = storage_path("app/private/tenants/{$tenantId}/uploads/{$folder}/{$filename}");

        abort_unless(is_file($path), 404);

        return response()->file($path, [
            'Cache-Control' => 'private, max-age=3600',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
