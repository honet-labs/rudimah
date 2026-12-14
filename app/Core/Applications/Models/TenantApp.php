<?php

namespace App\Core\Applications\Models;

use Illuminate\Database\Eloquent\Model;

class TenantApp extends Model
{
    protected $connection = 'platform';
    protected $table = 'tenant_apps';

    public $incrementing = false;
    protected $keyType = 'string';

    protected $fillable = [
        'id',
        'tenant_id',
        'app_slug',
        'is_enabled',
    ];

    protected $casts = [
        'is_enabled' => 'boolean',
    ];
}
