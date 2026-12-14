<?php

namespace App\Core\Tenancy\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Tenant extends Model
{
    protected $connection = 'platform';
    protected $table = 'tenants';

    public $incrementing = false;
    protected $keyType = 'string';

    protected $fillable = [
        'id',
        'code',
        'name',
        'slug',
        'status',
        'timezone',
    ];

    public function memberships(): HasMany
    {
        return $this->hasMany(TenantMembership::class, 'tenant_id');
    }

    /**
     * Ruang kerja baru otomatis mendapat entitlement seluruh modul yang aktif global.
     */
    protected static function booted(): void
    {
        static::created(function (Tenant $tenant) {
            foreach (\App\Core\Applications\AppRegistry::all() as $manifest) {
                if (!$manifest->enabled) {
                    continue;
                }

                \App\Core\Applications\Models\TenantApp::insertOrIgnore([
                    'id' => (string) \Illuminate\Support\Str::uuid(),
                    'tenant_id' => $tenant->id,
                    'app_slug' => $manifest->slug,
                    'is_enabled' => true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        });
    }
}
