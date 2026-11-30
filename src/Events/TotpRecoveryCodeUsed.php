<?php

declare(strict_types=1);

namespace Sopheak\JwtAuth\Events;

/**
 * Carries identifiers only: never the secret, a code or a recovery code.
 */
final readonly class TotpRecoveryCodeUsed
{
    public function __construct(
        public string $factorId,
        public string $userType,
        public string $userId,
    ) {
    }
}
