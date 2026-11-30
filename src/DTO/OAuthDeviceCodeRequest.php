<?php

declare(strict_types=1);

namespace Sopheak\JwtAuth\DTO;

use Carbon\CarbonInterface;
use Sopheak\JwtAuth\Models\OAuthClient;

/**
 * What the verification page shows once the user typed a user code: which client asks, for what.
 */
final readonly class OAuthDeviceCodeRequest
{
    /** @param array<int, string> $scopes */
    public function __construct(
        public OAuthClient $client,
        public array $scopes,
        public CarbonInterface $expiresAt,
    ) {
    }
}
