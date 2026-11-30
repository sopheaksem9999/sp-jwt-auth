<?php

declare(strict_types=1);

namespace Sopheak\JwtAuth\Exceptions;

use Illuminate\Auth\AuthenticationException as ParentException;
use Sopheak\JwtAuth\Contracts\OAuthErrorException;

final class OAuthExpiredTokenException extends ParentException implements OAuthErrorException
{
    public function oauthError(): string
    {
        return 'expired_token';
    }

    public function oauthStatus(): int
    {
        return 400;
    }
}
