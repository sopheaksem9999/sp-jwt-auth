<?php

declare(strict_types=1);

namespace Sopheak\JwtAuth\DTO;

/**
 * What the app shows the user once, to set up an authenticator app. Draw `uri` as a
 * QR code (the package draws nothing) and offer `secret` for manual entry.
 */
final readonly class TotpEnrolment
{
    public function __construct(
        public string $factorId,
        public string $secret,
        public string $uri,
    ) {
    }

    /** Keeps the secret out of dumps and logs.
     * @return array<string, string> */
    public function __debugInfo(): array
    {
        return ['factorId' => $this->factorId, 'secret' => '***', 'uri' => '***'];
    }
}
