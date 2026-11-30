<?php

declare(strict_types=1);

namespace Sopheak\JwtAuth\Events;

use Sopheak\JwtAuth\Models\OAuthAccessToken;

/**
 * An access token was exchanged (RFC 8693) for a narrower one. `OAuthTokenIssued` fires too, for the new token.
 */
final readonly class OAuthTokenExchanged
{
    public function __construct(
        public OAuthAccessToken $accessToken,
        public string $subjectTokenId,
        public string $clientId,
    ) {
    }
}
