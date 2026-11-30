<?php

declare(strict_types=1);

namespace Sopheak\JwtAuth\Tests\Unit;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Sopheak\JwtAuth\Support\Totp;

final class TotpTest extends TestCase
{
    /** RFC 6238 appendix B, SHA1, secret "12345678901234567890", 8 digits.
     * @return array<int, int[]|string[]> */
    public static function rfcVectors(): array
    {
        return [
            [59, '94287082'],
            [1111111109, '07081804'],
            [1111111111, '14050471'],
            [1234567890, '89005924'],
            [2000000000, '69279037'],
            [20000000000, '65353130'],
        ];
    }

    #[DataProvider('rfcVectors')]
    public function test_it_matches_the_rfc_6238_test_vectors(int $time, string $expected): void
    {
        $secret = Totp::base32Encode('12345678901234567890');

        $this->assertSame($expected, Totp::code($secret, Totp::step($time, 30), 8));
    }

    public function test_base32_round_trips_and_ignores_case_spaces_and_padding(): void
    {
        $raw = random_bytes(20);
        $encoded = Totp::base32Encode($raw);

        $this->assertSame($raw, Totp::base32Decode($encoded));
        $this->assertSame($raw, Totp::base32Decode(strtolower(chunk_split($encoded, 4, ' ')) . '===='));
        $this->assertSame('MZXW6', Totp::base32Encode('foo'));
    }

    public function test_it_rejects_a_secret_with_characters_outside_base32(): void
    {
        $this->expectException(InvalidArgumentException::class);

        Totp::base32Decode('NOT-VALID-1');
    }

    public function test_a_random_secret_is_160_bits_of_base32(): void
    {
        $secret = Totp::randomSecret();

        $this->assertSame(32, strlen($secret));
        $this->assertNotSame($secret, Totp::randomSecret());
        $this->assertSame(20, strlen(Totp::base32Decode($secret)));
    }

    public function test_the_otpauth_uri_is_encoded(): void
    {
        $uri = Totp::uri('JBSWY3DPEHPK3PXP', 'user@example.com', 'My App', 6, 30);

        $this->assertSame(
            'otpauth://totp/My%20App:user%40example.com?secret=JBSWY3DPEHPK3PXP&issuer=My%20App&algorithm=SHA1&digits=6&period=30',
            $uri,
        );
    }
}
