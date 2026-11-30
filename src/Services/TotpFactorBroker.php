<?php

declare(strict_types=1);

namespace Sopheak\JwtAuth\Services;

use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use LogicException;
use RuntimeException;
use Sopheak\JwtAuth\DTO\TokenContext;
use Sopheak\JwtAuth\DTO\TotpEnrolment;
use Sopheak\JwtAuth\Events\TotpCodeFailed;
use Sopheak\JwtAuth\Events\TotpConfirmed;
use Sopheak\JwtAuth\Events\TotpDisabled;
use Sopheak\JwtAuth\Events\TotpEnrolled;
use Sopheak\JwtAuth\Events\TotpLocked;
use Sopheak\JwtAuth\Events\TotpRecoveryCodeUsed;
use Sopheak\JwtAuth\Models\TotpFactor;
use Sopheak\JwtAuth\Models\TotpRecoveryCode;
use Sopheak\JwtAuth\Security\SecretHasher;
use Sopheak\JwtAuth\Support\Totp;

/**
 * Authenticator-app (TOTP, RFC 6238) second factor: enrol, confirm, verify an MFA
 * challenge, recovery codes. The app owns the UI and the policy of when to ask.
 *
 * Every failure is the same generic AuthenticationException, whatever the cause
 * (wrong code, replayed code, locked factor, no factor), so a caller learns nothing.
 */
final readonly class TotpFactorBroker
{
    private const string RECOVERY_ALPHABET = 'abcdefghjkmnpqrstuvwxyz23456789';

    public function __construct(
        private SecretHasher $hasher,
        private MfaChallengeBroker $challenges,
    ) {
    }

    /**
     * Start (or restart) enrolment. The factor counts as MFA only after confirm().
     *
     * @throws LogicException when the user already has a confirmed authenticator
     */
    public function enrol(Authenticatable $user): TotpEnrolment
    {
        $this->assertEnabled();

        $existing = $this->factorFor($user);

        if ($existing instanceof TotpFactor && $existing->confirmed_at !== null) {
            throw new LogicException('An authenticator is already enrolled; disable it first.');
        }

        $secret = Totp::randomSecret();

        $factor = DB::transaction(function () use ($user, $secret): TotpFactor {
            TotpFactor::query()->where('user_type', $user::class)->where('user_id', (string) $user->getAuthIdentifier())->whereNull('confirmed_at')->delete();

            return TotpFactor::query()->create([
                'id' => (string) Str::uuid(),
                'user_type' => $user::class,
                'user_id' => (string) $user->getAuthIdentifier(),
                'secret_encrypted' => $this->encrypter()->encryptString($secret),
            ]);
        });

        Event::dispatch(new TotpEnrolled($factor->id, $factor->user_type, (string) $factor->user_id));

        $account = (string) (data_get($user, 'email') ?? $user->getAuthIdentifier());

        return new TotpEnrolment(
            factorId: $factor->id,
            secret: $secret,
            uri: Totp::uri($secret, $account, (string) config('sp-jwt-auth.mfa.totp.issuer'), $this->digits(), $this->period()),
        );
    }

    /**
     * Confirm enrolment with the first code from the app.
     *
     * @return list<string> the recovery codes, shown to the user once
     * @throws AuthenticationException on a wrong code
     */
    public function confirm(Authenticatable $user, string $code): array
    {
        $this->assertEnabled();
        $factor = $this->factorFor($user);

        if (! $factor instanceof TotpFactor || $factor->confirmed_at !== null) {
            throw $this->invalid();
        }

        $this->consume($factor, $code, 'totp', confirming: true);

        $codes = $this->replaceRecoveryCodes($factor);
        Event::dispatch(new TotpConfirmed($factor->id, $factor->user_type, (string) $factor->user_id));

        return $codes;
    }

    /**
     * Answer an MFA challenge with an authenticator code.
     *
     * @throws AuthenticationException
     */
    public function verifyTotp(string $challengeId, string $code): TokenContext
    {
        return $this->verifyChallenge($challengeId, $code, 'totp');
    }

    /**
     * Answer an MFA challenge with a recovery code (single use).
     *
     * @throws AuthenticationException
     */
    public function verifyRecoveryCode(string $challengeId, string $code): TokenContext
    {
        return $this->verifyChallenge($challengeId, $code, 'recovery');
    }

    /**
     * Remove the authenticator. Needs proof: a current code or a recovery code.
     *
     * @throws AuthenticationException
     */
    public function disable(Authenticatable $user, string $code): void
    {
        $this->assertEnabled();
        $factor = $this->confirmedFactorOrFail($user);

        $this->consume($factor, $code, 'either');

        // Explicit, not left to the foreign key: SQLite does not enforce it unless asked to.
        DB::transaction(static function () use ($factor): void {
            TotpRecoveryCode::query()->where('factor_id', $factor->id)->delete();
            $factor->delete();
        });
        Event::dispatch(new TotpDisabled($factor->id, $factor->user_type, (string) $factor->user_id));
    }

    /**
     * Replace the recovery codes. Needs proof: a current code or a recovery code.
     *
     * @return list<string>
     * @throws AuthenticationException
     */
    public function regenerateRecoveryCodes(Authenticatable $user, string $code): array
    {
        $this->assertEnabled();
        $factor = $this->confirmedFactorOrFail($user);

        $this->consume($factor, $code, 'either');

        return $this->replaceRecoveryCodes($factor);
    }

    public function hasConfirmedFactor(Authenticatable $user): bool
    {
        return (bool) config('sp-jwt-auth.mfa.totp.enabled', false)
            && TotpFactor::query()
                ->where('user_type', $user::class)
                ->where('user_id', (string) $user->getAuthIdentifier())
                ->whereNotNull('confirmed_at')
                ->exists();
    }

    private function verifyChallenge(string $challengeId, string $code, string $kind): TokenContext
    {
        $this->assertEnabled();
        $challenge = $this->challenges->resolve($challengeId);

        $factor = TotpFactor::query()
            ->where('user_type', $challenge->user_type)
            ->where('user_id', (string) $challenge->user_id)
            ->whereNotNull('confirmed_at')
            ->first();

        if (! $factor instanceof TotpFactor) {
            throw $this->invalid();
        }

        $this->consume($factor, $code, $kind);

        return $this->challenges->complete($challengeId);
    }

    /**
     * Spend one code ('totp', 'recovery' or 'either') against a factor, or throw.
     *
     * The attempt counters are committed before anything is thrown, so a rolled-back
     * exception can never reset the brute-force protection.
     *
     * @throws AuthenticationException
     */
    private function consume(TotpFactor $factor, string $code, string $kind, bool $confirming = false): void
    {
        $code = trim($code);

        /** @var array{0: string, 1: bool} $outcome */
        $outcome = DB::transaction(function () use ($factor, $code, $kind, $confirming): array {
            $locked = TotpFactor::query()->whereKey($factor->id)->lockForUpdate()->first();

            if (! $locked instanceof TotpFactor || ($locked->locked_until !== null && $locked->locked_until->isFuture())) {
                return ['locked', false];
            }

            if (in_array($kind, ['totp', 'either'], true) && $this->acceptTotp($locked, $code)) {
                $locked->forceFill([
                    'confirmed_at' => $confirming ? now() : $locked->confirmed_at,
                    'failed_attempts' => 0,
                    'locked_until' => null,
                ])->save();

                return ['ok', false];
            }

            if (in_array($kind, ['recovery', 'either'], true) && $this->acceptRecoveryCode($locked, $code)) {
                $locked->forceFill(['failed_attempts' => 0, 'locked_until' => null])->save();

                return ['recovery', false];
            }

            $attempts = $locked->failed_attempts + 1;
            $lockNow = $attempts >= max(1, (int) config('sp-jwt-auth.mfa.totp.max_attempts', 5));

            $locked->forceFill([
                'failed_attempts' => $lockNow ? 0 : $attempts,
                'locked_until' => $lockNow ? now()->addMinutes((int) config('sp-jwt-auth.mfa.totp.lockout_minutes', 15)) : null,
            ])->save();

            return ['failed', $lockNow];
        });

        [$status, $lockedNow] = $outcome;

        if ($status === 'recovery') {
            Event::dispatch(new TotpRecoveryCodeUsed($factor->id, $factor->user_type, (string) $factor->user_id));

            return;
        }

        if ($status === 'ok') {
            return;
        }

        if ($status === 'failed') {
            Event::dispatch(new TotpCodeFailed($factor->id, $factor->user_type, (string) $factor->user_id));
        }

        if ($lockedNow) {
            Event::dispatch(new TotpLocked($factor->id, $factor->user_type, (string) $factor->user_id));
        }

        throw $this->invalid();
    }

    /**
     * Accepts a code of the current step or `window` steps either side, but never a step
     * at or before the last accepted one (replay). Every candidate is compared, so the time
     * taken does not show which step matched.
     */
    private function acceptTotp(TotpFactor $factor, string $code): bool
    {
        $code = str_replace(' ', '', $code);
        $secret = $this->encrypter()->decryptString($factor->secret_encrypted);
        $current = Totp::step(now()->getTimestamp(), $this->period());
        $window = max(0, (int) config('sp-jwt-auth.mfa.totp.window', 1));
        $matched = null;

        for ($step = $current - $window; $step <= $current + $window; $step++) {
            $expected = Totp::code($secret, $step, $this->digits());

            if (hash_equals($expected, $code) && ($factor->last_used_step === null || $step > $factor->last_used_step)) {
                $matched = $step;
            }
        }

        if ($matched === null) {
            return false;
        }

        $factor->forceFill(['last_used_step' => $matched]);

        return true;
    }

    private function acceptRecoveryCode(TotpFactor $factor, string $code): bool
    {
        $normalized = $this->normalizeRecoveryCode($code);

        if ($normalized === '') {
            return false;
        }

        $matched = null;

        foreach (TotpRecoveryCode::query()->where('factor_id', $factor->id)->whereNull('used_at')->get() as $row) {
            if ($this->hasher->verify($normalized, $row->code_hash, $row->hash_key_id)) {
                $matched = $row;
            }
        }

        if (! $matched instanceof TotpRecoveryCode) {
            return false;
        }

        // The factor row is locked, so two requests cannot both spend the same code.
        return TotpRecoveryCode::query()->whereKey($matched->id)->whereNull('used_at')->update(['used_at' => now()]) === 1;
    }

    /** @return list<string> */
    private function replaceRecoveryCodes(TotpFactor $factor): array
    {
        $plain = [];

        DB::transaction(function () use ($factor, &$plain): void {
            TotpRecoveryCode::query()->where('factor_id', $factor->id)->delete();

            foreach (range(1, max(1, (int) config('sp-jwt-auth.mfa.totp.recovery_codes', 10))) as $ignored) {
                $code = $this->randomRecoveryCode();
                $hash = $this->hasher->hash($this->normalizeRecoveryCode($code));

                TotpRecoveryCode::query()->create([
                    'id' => (string) Str::uuid(),
                    'factor_id' => $factor->id,
                    'code_hash' => $hash['hash'],
                    'hash_key_id' => $hash['hash_key_id'],
                ]);

                $plain[] = $code;
            }
        });

        return $plain;
    }

    private function randomRecoveryCode(): string
    {
        $chars = '';

        for ($i = 0; $i < 10; $i++) {
            $chars .= self::RECOVERY_ALPHABET[random_int(0, strlen(self::RECOVERY_ALPHABET) - 1)];
        }

        return substr($chars, 0, 5) . '-' . substr($chars, 5);
    }

    private function normalizeRecoveryCode(string $code): string
    {
        return strtolower(str_replace(['-', ' '], '', trim($code)));
    }

    private function factorFor(Authenticatable $user): ?TotpFactor
    {
        return TotpFactor::query()
            ->where('user_type', $user::class)
            ->where('user_id', (string) $user->getAuthIdentifier())
            ->first();
    }

    private function confirmedFactorOrFail(Authenticatable $user): TotpFactor
    {
        $factor = $this->factorFor($user);

        if (! $factor instanceof TotpFactor || $factor->confirmed_at === null) {
            throw $this->invalid();
        }

        return $factor;
    }

    private function invalid(): AuthenticationException
    {
        return new AuthenticationException('The code is invalid.');
    }

    private function assertEnabled(): void
    {
        if (! (bool) config('sp-jwt-auth.mfa.totp.enabled', false)) {
            throw new RuntimeException('TOTP is disabled. Set sp-jwt-auth.mfa.totp.enabled to true.');
        }
    }

    private function digits(): int
    {
        return min(10, max(6, (int) config('sp-jwt-auth.mfa.totp.digits', 6)));
    }

    private function period(): int
    {
        return max(1, (int) config('sp-jwt-auth.mfa.totp.period', 30));
    }

    /**
     * The secret's own key. APP_KEY is deliberately not a fallback: a leaked APP_KEY
     * must not also unlock every authenticator secret.
     */
    private function encrypter(): Encrypter
    {
        $key = (string) config('sp-jwt-auth.mfa.totp.encryption_key', '');

        if ($key === '') {
            throw new RuntimeException('Set sp-jwt-auth.mfa.totp.encryption_key (SP_JWT_TOTP_ENCRYPTION_KEY) to a base64: 32-byte key.');
        }

        $raw = str_starts_with($key, 'base64:') ? base64_decode(substr($key, 7), true) : $key;

        if (! is_string($raw) || strlen($raw) !== 32) {
            throw new RuntimeException('The TOTP encryption key must be 32 bytes (use a base64: prefixed key).');
        }

        return new Encrypter($raw, 'aes-256-gcm');
    }
}
