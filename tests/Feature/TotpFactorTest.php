<?php

declare(strict_types=1);

namespace Sopheak\JwtAuth\Tests\Feature;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use LogicException;
use Override;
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
use Sopheak\JwtAuth\Services\MfaChallengeBroker;
use Sopheak\JwtAuth\Services\TotpFactorBroker;
use Sopheak\JwtAuth\Support\Totp;
use Sopheak\JwtAuth\Tests\Fixtures\User;
use Sopheak\JwtAuth\Tests\TestCase;

final class TotpFactorTest extends TestCase
{
    #[Override]
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('sp-jwt-auth.mfa.enabled', true);
        $app['config']->set('sp-jwt-auth.mfa.totp.enabled', true);
        $app['config']->set('sp-jwt-auth.mfa.totp.encryption_key', 'base64:' . base64_encode(str_repeat('k', 32)));
    }

    private function broker(): TotpFactorBroker
    {
        return app(TotpFactorBroker::class);
    }

    private function codeFor(string $secret, int $stepOffset = 0): string
    {
        return Totp::code($secret, Totp::step(now()->getTimestamp(), 30) + $stepOffset);
    }

    /** @return array{0: User, 1: string, 2: list<string>} user, secret, recovery codes */
    private function enrolled(): array
    {
        $user = $this->createUser();
        $enrolment = $this->broker()->enrol($user);
        $recovery = $this->broker()->confirm($user, $this->codeFor($enrolment->secret));

        return [$user, $enrolment->secret, $recovery];
    }

    private function challengeFor(User $user): string
    {
        return app(MfaChallengeBroker::class)->create($user, TokenContext::make())->id;
    }

    public function test_enrolment_gives_a_secret_and_an_otpauth_uri_but_counts_as_mfa_only_once_confirmed(): void
    {
        $user = $this->createUser(['email' => 'ann@example.com']);

        $enrolment = $this->broker()->enrol($user);

        $this->assertInstanceOf(TotpEnrolment::class, $enrolment);
        $this->assertSame(32, strlen($enrolment->secret));
        $this->assertStringStartsWith('otpauth://totp/', $enrolment->uri);
        $this->assertStringContainsString('ann%40example.com', $enrolment->uri);
        $this->assertFalse($this->broker()->hasConfirmedFactor($user));
        $this->assertSame(['otp'], app(MfaChallengeBroker::class)->create($user, TokenContext::make())->methods);
    }

    public function test_the_secret_is_encrypted_in_the_database_and_hidden_from_serialisation(): void
    {
        $user = $this->createUser();
        $enrolment = $this->broker()->enrol($user);

        $raw = (string) DB::table('sp_jwt_totp_factors')->value('secret_encrypted');

        $this->assertNotSame('', $raw);
        $this->assertStringNotContainsString($enrolment->secret, $raw);
        $this->assertArrayNotHasKey('secret_encrypted', TotpFactor::query()->firstOrFail()->toArray());
        $this->assertStringNotContainsString($enrolment->secret, print_r($enrolment, true));
    }

    public function test_the_secret_cannot_be_read_with_another_key(): void
    {
        [$user, $secret] = $this->enrolled();
        config()->set('sp-jwt-auth.mfa.totp.encryption_key', 'base64:' . base64_encode(str_repeat('x', 32)));

        $this->expectException(DecryptException::class);
        $this->broker()->verifyTotp($this->challengeFor($user), $this->codeFor($secret));
    }

    public function test_it_refuses_to_run_without_its_own_key_even_when_app_key_is_set(): void
    {
        config()->set('sp-jwt-auth.mfa.totp.encryption_key');
        config()->set('app.key', 'base64:' . base64_encode(str_repeat('a', 32)));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('encryption_key');
        $this->broker()->enrol($this->createUser());
    }

    public function test_it_is_off_by_default(): void
    {
        config()->set('sp-jwt-auth.mfa.totp.enabled', false);

        $this->expectException(RuntimeException::class);
        $this->broker()->enrol($this->createUser());
    }

    public function test_confirming_with_the_first_code_returns_ten_single_use_recovery_codes(): void
    {
        Event::fake([TotpEnrolled::class, TotpConfirmed::class]);
        [$user, , $recovery] = $this->enrolled();

        $this->assertCount(10, $recovery);
        $this->assertMatchesRegularExpression('/^[a-z2-9]{5}-[a-z2-9]{5}$/', $recovery[0]);
        $this->assertTrue($this->broker()->hasConfirmedFactor($user));
        $this->assertSame(['otp', 'totp'], app(MfaChallengeBroker::class)->create($user, TokenContext::make())->methods);
        $this->assertNotContains($recovery[0], DB::table('sp_jwt_totp_recovery_codes')->pluck('code_hash')->all());
        Event::assertDispatched(TotpEnrolled::class);
        Event::assertDispatched(TotpConfirmed::class);
    }

    public function test_a_wrong_confirmation_code_leaves_the_factor_unconfirmed(): void
    {
        $user = $this->createUser();
        $this->broker()->enrol($user);

        $this->expectException(AuthenticationException::class);
        try {
            $this->broker()->confirm($user, '000000');
        } finally {
            $this->assertFalse($this->broker()->hasConfirmedFactor($user));
        }
    }

    public function test_enrolling_again_replaces_an_unconfirmed_factor_but_not_a_confirmed_one(): void
    {
        $user = $this->createUser();
        $first = $this->broker()->enrol($user);
        $second = $this->broker()->enrol($user);

        $this->assertNotSame($first->secret, $second->secret);
        $this->assertSame(1, TotpFactor::query()->count());

        $this->broker()->confirm($user, $this->codeFor($second->secret));
        $this->expectException(LogicException::class);
        $this->broker()->enrol($user);
    }

    public function test_a_valid_code_completes_the_mfa_challenge(): void
    {
        [$user, $secret] = $this->enrolled();
        $this->travel(30)->seconds();

        $context = $this->broker()->verifyTotp($this->challengeFor($user), $this->codeFor($secret));

        $this->assertInstanceOf(TokenContext::class, $context);
    }

    public function test_a_code_cannot_be_used_twice(): void
    {
        [$user, $secret] = $this->enrolled();
        $this->travel(30)->seconds();
        $code = $this->codeFor($secret);

        $this->broker()->verifyTotp($this->challengeFor($user), $code);

        $this->expectException(AuthenticationException::class);
        $this->broker()->verifyTotp($this->challengeFor($user), $code);
    }

    public function test_an_earlier_step_than_the_last_used_one_is_refused_but_a_later_one_works(): void
    {
        [$user, $secret] = $this->enrolled();
        $this->travel(60)->seconds();

        $this->broker()->verifyTotp($this->challengeFor($user), $this->codeFor($secret, 0));

        try {
            $this->broker()->verifyTotp($this->challengeFor($user), $this->codeFor($secret, -1));
            $this->fail('A step older than the last accepted one was accepted.');
        } catch (AuthenticationException) {
            $this->assertTrue(true);
        }

        $this->assertInstanceOf(TokenContext::class, $this->broker()->verifyTotp($this->challengeFor($user), $this->codeFor($secret, 1)));
    }

    public function test_clock_drift_of_one_step_is_accepted_and_two_is_not(): void
    {
        [$user, $secret] = $this->enrolled();
        $this->travel(120)->seconds();

        $this->assertInstanceOf(TokenContext::class, $this->broker()->verifyTotp($this->challengeFor($user), $this->codeFor($secret, -1)));

        $this->travel(120)->seconds();
        $this->expectException(AuthenticationException::class);
        $this->broker()->verifyTotp($this->challengeFor($user), $this->codeFor($secret, -2));
    }

    public function test_five_wrong_codes_lock_the_factor_even_against_the_right_code_until_it_unlocks(): void
    {
        Event::fake([TotpCodeFailed::class, TotpLocked::class]);
        [$user, $secret] = $this->enrolled();
        $this->travel(30)->seconds();

        foreach (range(1, 5) as $ignored) {
            try {
                $this->broker()->verifyTotp($this->challengeFor($user), '000000');
            } catch (AuthenticationException) {
            }
        }

        Event::assertDispatchedTimes(TotpCodeFailed::class, 5);
        Event::assertDispatchedTimes(TotpLocked::class, 1);

        try {
            $this->broker()->verifyTotp($this->challengeFor($user), $this->codeFor($secret));
            $this->fail('A locked factor accepted the right code.');
        } catch (AuthenticationException) {
            $this->assertTrue(true);
        }

        $this->travel(16)->minutes();
        $this->assertInstanceOf(TokenContext::class, $this->broker()->verifyTotp($this->challengeFor($user), $this->codeFor($secret)));
    }

    public function test_a_failed_attempt_is_recorded_even_though_the_call_throws(): void
    {
        [$user] = $this->enrolled();

        try {
            $this->broker()->verifyTotp($this->challengeFor($user), '000000');
        } catch (AuthenticationException) {
        }

        $this->assertSame(1, TotpFactor::query()->firstOrFail()->failed_attempts);
    }

    public function test_a_recovery_code_works_once(): void
    {
        Event::fake([TotpRecoveryCodeUsed::class]);
        [$user, , $recovery] = $this->enrolled();

        $this->assertInstanceOf(TokenContext::class, $this->broker()->verifyRecoveryCode($this->challengeFor($user), strtoupper($recovery[0])));
        Event::assertDispatched(TotpRecoveryCodeUsed::class);
        $this->assertSame(1, TotpRecoveryCode::query()->whereNotNull('used_at')->count());

        $this->expectException(AuthenticationException::class);
        $this->broker()->verifyRecoveryCode($this->challengeFor($user), $recovery[0]);
    }

    public function test_a_recovery_code_is_not_accepted_as_a_totp_code_or_the_other_way_round(): void
    {
        [$user, $secret, $recovery] = $this->enrolled();
        $this->travel(30)->seconds();

        try {
            $this->broker()->verifyTotp($this->challengeFor($user), $recovery[0]);
            $this->fail('A recovery code passed as a TOTP code.');
        } catch (AuthenticationException) {
        }

        $this->expectException(AuthenticationException::class);
        $this->broker()->verifyRecoveryCode($this->challengeFor($user), $this->codeFor($secret));
    }

    public function test_a_user_without_a_confirmed_factor_cannot_answer_a_challenge(): void
    {
        $user = $this->createUser();
        $this->broker()->enrol($user);

        $this->expectException(AuthenticationException::class);
        $this->broker()->verifyTotp($this->challengeFor($user), '123456');
    }

    public function test_another_users_factor_is_never_used(): void
    {
        [, $secret] = $this->enrolled();
        $other = $this->createUser(['email' => 'other@example.com', 'username' => 'other']);

        $this->expectException(AuthenticationException::class);
        $this->broker()->verifyTotp($this->challengeFor($other), $this->codeFor($secret));
    }

    public function test_disabling_needs_proof_and_then_removes_the_factor_and_codes(): void
    {
        Event::fake([TotpDisabled::class]);
        [$user, $secret] = $this->enrolled();

        try {
            $this->broker()->disable($user, '000000');
            $this->fail('Disabled without proof.');
        } catch (AuthenticationException) {
            $this->assertTrue($this->broker()->hasConfirmedFactor($user));
        }

        $this->travel(30)->seconds();
        $this->broker()->disable($user, $this->codeFor($secret));

        $this->assertFalse($this->broker()->hasConfirmedFactor($user));
        $this->assertSame(0, TotpRecoveryCode::query()->count());
        Event::assertDispatched(TotpDisabled::class);
    }

    public function test_disabling_with_a_recovery_code_works(): void
    {
        [$user, , $recovery] = $this->enrolled();

        $this->broker()->disable($user, $recovery[3]);

        $this->assertFalse($this->broker()->hasConfirmedFactor($user));
    }

    public function test_regenerating_recovery_codes_needs_proof_and_invalidates_the_old_ones(): void
    {
        [$user, $secret, $old] = $this->enrolled();

        try {
            $this->broker()->regenerateRecoveryCodes($user, '000000');
            $this->fail('Regenerated without proof.');
        } catch (AuthenticationException) {
        }

        $this->travel(30)->seconds();
        $new = $this->broker()->regenerateRecoveryCodes($user, $this->codeFor($secret));

        $this->assertCount(10, $new);
        $this->assertSame([], array_intersect($old, $new));

        $this->expectException(AuthenticationException::class);
        $this->broker()->verifyRecoveryCode($this->challengeFor($user), $old[0]);
    }

    public function test_events_carry_identifiers_only(): void
    {
        Event::fake([TotpEnrolled::class]);
        $user = $this->createUser();
        $enrolment = $this->broker()->enrol($user);

        Event::assertDispatched(TotpEnrolled::class, function (TotpEnrolled $event) use ($enrolment, $user): bool {
            $this->assertSame($enrolment->factorId, $event->factorId);
            $this->assertSame($user::class, $event->userType);
            $this->assertStringNotContainsString($enrolment->secret, serialize($event));

            return true;
        });
    }
}
