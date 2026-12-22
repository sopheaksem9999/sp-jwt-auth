<?php

declare(strict_types=1);

namespace Sopheak\JwtAuth\Exceptions;

use InvalidArgumentException as ParentException;
use Sopheak\JwtAuth\Contracts\OAuthErrorException;

/** RFC 8707 §2: the requested resource is missing, malformed or not allowed. */
final class OAuthInvalidTargetException extends ParentException implements OAuthErrorException
{
    public function oauthError(): string
    {
        return 'invalid_target';
    }

    public function oauthStatus(): int
    {
        return 400;
    }
}
