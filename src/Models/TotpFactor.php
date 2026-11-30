<?php

declare(strict_types=1);

namespace Sopheak\JwtAuth\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class TotpFactor extends Model
{
    protected $table = 'sp_jwt_totp_factors';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];

    protected $hidden = [
        'secret_encrypted',
    ];

    protected $casts = [
        'confirmed_at' => 'datetime',
        'locked_until' => 'datetime',
        'last_used_step' => 'integer',
        'failed_attempts' => 'integer',
    ];

    /** @return HasMany<TotpRecoveryCode, $this> */
    public function recoveryCodes(): HasMany
    {
        return $this->hasMany(TotpRecoveryCode::class, 'factor_id');
    }
}
