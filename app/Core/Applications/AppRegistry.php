<?php

namespace App\Core\Applications;

class AppRegistry
{
    public static function all(): array
    {
        $modules = config('rudimah.modules', []);
        $manifests = [];

        foreach ($modules as $mod) {
            $manifests[] = new AppManifest(
                key: $mod['key'],
                slug: $mod['slug'],
                name: $mod['name'],
                description: $mod['description'],
                enabled: $mod['enabled'] ?? false,
            );
        }

        return $manifests;
    }

    public static function find(string $key): ?AppManifest
    {
        foreach (self::all() as $manifest) {
            if ($manifest->key === $key || $manifest->slug === $key) {
                return $manifest;
            }
        }

        return null;
    }

    /**
     * Apakah aplikasi aktif secara global dan di-entitle ke ruang kerja tertentu.
     */
    public static function isEnabledForTenant(string $tenantId, string $key): bool
    {
        $manifest = self::find($key);

        if (!$manifest || !$manifest->enabled) {
            return false;
        }

        $rows = \App\Core\Applications\Models\TenantApp::query()
            ->where('tenant_id', $tenantId)
            ->where('app_slug', $manifest->slug);

        // Tanpa baris entitlement eksplisit, modul mengikuti status global (default aktif).
        return $rows->exists() ? (bool) $rows->value('is_enabled') : true;
    }
}
