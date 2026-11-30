<?php

declare(strict_types=1);

namespace Sopheak\JwtAuth\Support;

use InvalidArgumentException;

/**
 * RFC 4226 (HOTP) and RFC 6238 (TOTP) with HMAC-SHA1, the algorithm every authenticator
 * app supports, and RFC 4648 base32 for the shared secret.
 */
final class Totp
{
    private const string ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    /** The 30-second (by default) step a Unix time falls in. */
    public static function step(int $time, int $period = 30): int
    {
        return intdiv($time, max(1, $period));
    }

    /** The code for one step. $secret is base32. */
    public static function code(string $secret, int $step, int $digits = 6): string
    {
        $digits = min(10, max(6, $digits));
        $hash = hash_hmac('sha1', pack('J', $step), self::base32Decode($secret), true);
        $offset = ord($hash[19]) & 0x0F;
        $binary = ((ord($hash[$offset]) & 0x7F) << 24)
            | (ord($hash[$offset + 1]) << 16)
            | (ord($hash[$offset + 2]) << 8)
            | ord($hash[$offset + 3]);

        return str_pad((string) ($binary % (10 ** $digits)), $digits, '0', STR_PAD_LEFT);
    }

    /** 160 random bits as base32 (32 characters), the size RFC 4226 recommends. */
    public static function randomSecret(): string
    {
        return self::base32Encode(random_bytes(20));
    }

    public static function uri(string $secret, string $account, string $issuer, int $digits = 6, int $period = 30): string
    {
        return sprintf(
            'otpauth://totp/%s:%s?secret=%s&issuer=%s&algorithm=SHA1&digits=%d&period=%d',
            rawurlencode($issuer),
            rawurlencode($account),
            $secret,
            rawurlencode($issuer),
            $digits,
            $period,
        );
    }

    public static function base32Encode(string $raw): string
    {
        $bits = '';
        foreach (str_split($raw) as $char) {
            $bits .= str_pad(decbin(ord($char)), 8, '0', STR_PAD_LEFT);
        }

        $encoded = '';
        foreach (str_split($bits, 5) as $chunk) {
            $encoded .= self::ALPHABET[bindec(str_pad($chunk, 5, '0', STR_PAD_RIGHT))];
        }

        return $encoded;
    }

    /** @throws InvalidArgumentException on a character outside the base32 alphabet */
    public static function base32Decode(string $encoded): string
    {
        $clean = strtoupper(str_replace([' ', '-', '='], '', $encoded));

        if ($clean === '' || preg_match('/^[A-Z2-7]+$/', $clean) !== 1) {
            throw new InvalidArgumentException('The secret is not valid base32.');
        }

        $bits = '';
        foreach (str_split($clean) as $char) {
            $bits .= str_pad(decbin((int) strpos(self::ALPHABET, $char)), 5, '0', STR_PAD_LEFT);
        }

        $raw = '';
        foreach (str_split($bits, 8) as $byte) {
            if (strlen($byte) === 8) {
                $raw .= chr((int) bindec($byte));
            }
        }

        return $raw;
    }
}
