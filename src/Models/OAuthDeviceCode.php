<?php

declare(strict_types=1);

namespace Sopheak\JwtAuth\Models;

use Illuminate\Database\Eloquent\Model;

final class OAuthDeviceCode extends Model
{
    protected $table = 'sp_oauth_device_codes';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];

    protected $hidden = [
        'device_secret_hash',
        'user_code_hash',
        'hash_key_id',
    ];

    protected $casts = [
        'scopes' => 'array',
        'interval_seconds' => 'integer',
        'last_polled_at' => 'datetime',
        'consumed_at' => 'datetime',
        'expires_at' => 'datetime',
    ];
}
