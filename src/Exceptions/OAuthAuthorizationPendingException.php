<?php

declare(strict_types=1);

namespace Sopheak\JwtAuth\Exceptions;

use Illuminate\Auth\AuthenticationException as ParentException;
use Sopheak\JwtAuth\Contracts\OAuthErrorException;

final class OAuthAuthorizationPendingException extends ParentException implements OAuthErrorException
{
    public function oauthError(): string
    {
        return 'authorization_pending';
    }

    public function oauthStatus(): int
    {
        return 400;
    }
}
