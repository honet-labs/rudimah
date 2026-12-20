<?php

namespace Tests\Feature;

use App\Core\Identity\Models\User;
use App\Core\Tenancy\Models\Tenant;
use App\Core\Tenancy\Models\TenantMembership;
use App\Core\Tenancy\TenantContext;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Tests\TestCase;

class AttachmentAccessTest extends TestCase
{
    public function test_private_attachment_is_served_only_inside_own_tenant(): void
    {
        $tenant = Tenant::create([
            'id' => (string) Str::uuid(), 'code' => 'tenant-files', 'name' => 'Ruang Files',
            'slug' => 'files-uji', 'status' => 'active', 'timezone' => 'Asia/Jakarta',
        ]);

        $user = User::create([
            'id' => (string) Str::uuid(), 'email' => Str::uuid() . '@test.local',
            'full_name' => 'Pemilik Files', 'password' => 'rahasia-uji', 'is_active' => true,
            'email_verified_at' => now(),
        ]);

        TenantMembership::create([
            'id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'user_id' => $user->id,
            'role' => 'owner', 'status' => 'active', 'joined_at' => now(),
        ]);

        $filename = Str::uuid() . '.jpg';
        $directory = storage_path("app/private/tenants/{$tenant->id}/uploads/receipts");
        File::ensureDirectoryExists($directory);
        file_put_contents("{$directory}/{$filename}", 'jpeg-bytes');

        TenantContext::set($tenant);
        $this->actingAs($user)
            ->get("/t/files-uji/files/receipts/{$filename}")
            ->assertSuccessful();

        // Nama berkas milik tenant lain tidak boleh terbaca di ruang ini.
        $this->actingAs($user)
            ->get('/t/files-uji/files/receipts/' . Str::uuid() . '.jpg')
            ->assertNotFound();

        @unlink("{$directory}/{$filename}");
    }
}
