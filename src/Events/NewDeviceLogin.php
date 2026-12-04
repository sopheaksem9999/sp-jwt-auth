<?php

declare(strict_types=1);

namespace Sopheak\JwtAuth\Events;

use Illuminate\Contracts\Auth\Authenticatable;
use Sopheak\JwtAuth\Models\JwtAccessToken;

/**
 * A user signed in from a device (or, without a device id, an IP address and user
 * agent) that none of their earlier sessions used. Listen to it to send a "new
 * sign-in" email or push. It is not fired for a user's first ever sign-in, nor
 * for a refresh.
 */
final readonly class NewDeviceLogin
{
    public function __construct(
        public Authenticatable $user,
        public JwtAccessToken $accessToken,
    ) {
    }
}
