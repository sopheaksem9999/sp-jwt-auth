---
title: "Authenticator App (TOTP)"
description: "Let users answer an MFA challenge with a code from an authenticator app, with single-use recovery codes."
---

# Authenticator App (TOTP)

TOTP (RFC 6238) is the six-digit code an authenticator app shows every 30 seconds. It needs no SMS or email delivery and works offline. It is a method of the MFA challenge, next to the OTP-by-channel one. The package owns the factor, the codes and the checks. The app owns the screens and the decision of when to ask.

## Turn it on

```env
SP_JWT_MFA_ENABLED=true
SP_JWT_TOTP_ENABLED=true
SP_JWT_TOTP_ENCRYPTION_KEY=base64:...   # 32 random bytes
SP_JWT_TOTP_ISSUER="My App"
```

Generate the key once and keep it in your secret store:

```bash
php -r "echo 'base64:'.base64_encode(random_bytes(32)).PHP_EOL;"
```

The secret of every authenticator is encrypted with this key. `APP_KEY` is deliberately **not** a fallback: a leaked `APP_KEY` must not also unlock every authenticator. Without the key the broker refuses to run. Run `php artisan migrate` (the tables are always created and stay empty until you enable TOTP).

Other options under `sp-jwt-auth.mfa.totp`: `digits` (6), `period` (30), `window` (1 step either side for clock drift), `max_attempts` (5), `lockout_minutes` (15), `recovery_codes` (10).

## Enrol and confirm

```php
use Sopheak\JwtAuth\Services\TotpFactorBroker;

$enrolment = app(TotpFactorBroker::class)->enrol($user);
// $enrolment->secret  base32, for manual entry
// $enrolment->uri     otpauth://... : draw it as a QR code (the package draws nothing)

// After the user types the first code from the app:
$recoveryCodes = app(TotpFactorBroker::class)->confirm($user, $request->input('code'));
// Show these once. The database keeps only hashes.
```

An authenticator counts as MFA only after `confirm()`. Calling `enrol()` again before that replaces the unconfirmed one; after it, `enrol()` throws until the user disables the current authenticator.

## Answer an MFA challenge

When the user has a confirmed authenticator, `MfaChallengeBroker::create()` lists `totp` in the challenge's `methods` (`['otp', 'totp']`).

```php
$broker = app(TotpFactorBroker::class);

$context = $broker->verifyTotp($challengeId, $request->input('code'));          // authenticator code
$context = $broker->verifyRecoveryCode($challengeId, $request->input('code'));  // lost phone

$pair = app(JwtTokenService::class)->issueTokenPair($user, $context);
```

Both complete the challenge and return the stored `TokenContext`, like `OtpChallengeBroker::verifyOtp()`. Any failure is the same `AuthenticationException` ("The code is invalid."): a wrong code, a replayed code, a locked authenticator and a user without one look identical to the caller.

## What the package enforces

- A time step is accepted **once**: a code already used (and any older step) is refused.
- Five wrong codes lock the authenticator for 15 minutes, even against the right code. The counter is saved before the exception is thrown, so a rollback cannot reset it.
- Recovery codes are single use, hashed with the package's HMAC key, and accepted in any case with or without the dash.
- `disable()` and `regenerateRecoveryCodes()` need proof (a current code or a recovery code); without it they throw.

```php
$broker->disable($user, $code);
$newCodes = $broker->regenerateRecoveryCodes($user, $code);
```

## Events

`TotpEnrolled`, `TotpConfirmed`, `TotpCodeFailed`, `TotpLocked`, `TotpRecoveryCodeUsed`, `TotpDisabled`. Each carries `factorId`, `userType` and `userId` only, never the secret or a code. Listen to `TotpRecoveryCodeUsed` to tell the user a recovery code was spent.
