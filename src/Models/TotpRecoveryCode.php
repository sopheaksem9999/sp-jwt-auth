<?php

declare(strict_types=1);

namespace Sopheak\JwtAuth\Models;

use Illuminate\Database\Eloquent\Model;

final class TotpRecoveryCode extends Model
{
    protected $table = 'sp_jwt_totp_recovery_codes';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];

    protected $hidden = [
        'code_hash',
        'hash_key_id',
    ];

    protected $casts = [
        'used_at' => 'datetime',
    ];
}
