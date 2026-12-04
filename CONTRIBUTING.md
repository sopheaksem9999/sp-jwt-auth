# Contributing

Thanks for helping improve `sopheak/sp-jwt-auth`.

## Development Setup

```bash
composer install
pun_installer=$(mktemp)
curl -fsSL https://punphp.com/install -o "$pun_installer" && sh "$pun_installer" v0.4.7
rm -f "$pun_installer"
export PATH="$HOME/.pun/bin:$PATH"
composer quality
```

`composer quality` runs Pun format and lint checks, Rector dry-run, PHPStan, and PHPUnit. Run individual checks while developing.

```bash
composer test -- --filter=<TestClass>
composer analyse
composer format-check
composer lint
```

Use `composer format` to apply PSR-12 formatting. Pun lint tracks existing findings in `pun-baseline.toml` so new findings fail the gate.

## Pull Requests

- Keep changes focused on one behavior or documentation topic.
- Add or update tests for code changes.
- Update README or docs when public APIs, commands, config, or setup steps change.
- Do not commit real secrets, production signing keys, OAuth credentials, refresh tokens, API keys, or private customer data.
- Use Laravel schema builder for migrations and avoid database-specific SQL.

## Coding Standards

- PHP 8.3+ with `declare(strict_types=1)`.
- Prefer DTOs at service boundaries.
- Never use `APP_KEY` as a JWT signing key.
- Never log access tokens, refresh tokens, plaintext secrets, private keys, OTPs, or provider tokens.
- Keep refresh token rotation inside a database transaction.

## Release Notes

Add user-visible changes to `CHANGELOG.md` under `Unreleased`. Maintainers create release tags after the quality gate passes.
