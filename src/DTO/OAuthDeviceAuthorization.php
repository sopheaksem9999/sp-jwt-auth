<?php

declare(strict_types=1);

namespace Sopheak\JwtAuth\DTO;

/**
 * The answer to a device authorization request (RFC 8628 §3.2). `deviceCode` stays with the device,
 * `userCode` and the verification URI are shown to the user.
 */
final readonly class OAuthDeviceAuthorization
{
    public function __construct(
        public string $deviceCode,
        public string $userCode,
        public string $verificationUri,
        public string $verificationUriComplete,
        public int $expiresIn,
        public int $interval,
    ) {
    }

    /** @return array<string, int|string> */
    public function toArray(): array
    {
        return [
            'device_code' => $this->deviceCode,
            'user_code' => $this->userCode,
            'verification_uri' => $this->verificationUri,
            'verification_uri_complete' => $this->verificationUriComplete,
            'expires_in' => $this->expiresIn,
            'interval' => $this->interval,
        ];
    }

    /** Keeps the codes out of dumps and logs.
     * @return array<string, int|string> */
    public function __debugInfo(): array
    {
        return ['deviceCode' => '***', 'userCode' => '***', 'expiresIn' => $this->expiresIn, 'interval' => $this->interval];
    }
}
