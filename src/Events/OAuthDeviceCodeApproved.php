<?php

declare(strict_types=1);

namespace Sopheak\JwtAuth\Events;

/**
 * Carries identifiers only: never the device code or the user code.
 */
final readonly class OAuthDeviceCodeApproved
{
    public function __construct(
        public string $deviceCodeId,
        public string $clientId,
        public ?string $userType,
        public ?string $userId,
    ) {
    }
}
