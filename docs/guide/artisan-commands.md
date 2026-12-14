---
title: "Artisan Commands"
description: "Command reference for sopheak/sp-jwt-auth."
---

# Artisan Commands

> Commands use the `sp-jwt:` prefix, shared with the Go and Rust ports. The previous `sp-jwt-auth:<name>` names (`sp-jwt-auth:setup`, `sp-jwt-auth:install`, `sp-jwt-auth:validate`, `sp-jwt-auth:keys`, `sp-jwt-auth:jwks`, `sp-jwt-auth:prune`, `sp-jwt-auth:prune-devices`, `sp-jwt-auth:mcp`, `sp-jwt-auth:boost`, `sp-jwt-auth:agent`, `sp-jwt-auth:agent-init`) remain registered as **deprecated aliases** with identical behaviour, so existing scripts, cron entries and `.mcp.json` files keep working. Prefer `sp-jwt:*` in new code.

## Install

```bash
php artisan sp-jwt:install --keys
```

Publishes package config and migrations. With `--keys`, it also generates signing key material.

## Setup

```bash
php artisan sp-jwt:setup --keys
php artisan sp-jwt:setup --force
```

Publishes client scaffolding, attempts to add the `sp-jwt` API guard to `config/auth.php`, and optionally generates local PEM key files. With `--keys`, it writes `SP_JWT_ACTIVE_KID`, `SP_JWT_PRIVATE_KEY_PATH`, `SP_JWT_PUBLIC_KEY_PATH`, and `SP_JWT_REFRESH_HASH_KEY` to `.env`. Use `--skip-auth-guard` when the host app has a custom auth config and you want to add the guard manually.

## Validate

```bash
php artisan sp-jwt:validate
php artisan sp-jwt:validate --fix
```

Checks the configured guard, user provider, active signing key, hash key, and JWKS route. With `--fix`, it republishes package config/migrations and attempts the same safe `config/auth.php` guard patch as setup.

## Keys

```bash
php artisan sp-jwt:keys --generate --kid=2026-06-primary --pem
php artisan sp-jwt:keys --rotate --kid=2026-07-primary
php artisan sp-jwt:keys --retire --kid=2026-06-primary
php artisan sp-jwt:keys --revoke --kid=2026-06-primary --compromised
```

Use this command to manage JWT signing key lifecycle. Generate and rotate actions update `.env` by default:

```env
SP_JWT_ACTIVE_KID=2026-06-primary
SP_JWT_PRIVATE_KEY_PATH=storage/jwt-private-2026-06-primary.key
SP_JWT_PUBLIC_KEY_PATH=storage/jwt-public-2026-06-primary.key
SP_JWT_REFRESH_HASH_KEY=your-random-refresh-hash-secret
```

`SP_JWT_REFRESH_HASH_KEY` is only created when missing. Existing refresh hash secrets are preserved.

Flags:

- `--pem`: Output `.pem` files instead of `.key`
- `--write-env`: Deprecated; `.env` is updated by default
- `--no-write-env`: Print the required environment values without changing `.env`
- `--force`: Overwrite existing key files
- `--path`: Output directory (default: `storage`)
=======
Use this command to manage JWT signing key lifecycle.
>>>>>>> 11e06a7 (feat: add complete Laravel JWT auth package with OAuth support)

## JWKS

```bash
php artisan sp-jwt:jwks --pretty
php artisan sp-jwt:jwks --output=storage/app/jwks.json
php artisan sp-jwt:jwks --active-only
```

Prints or writes public JWKS payloads.

## Prune

```bash
php artisan sp-jwt:prune --expired-days=30 --revoked-days=30
php artisan sp-jwt:prune --dry-run
```

Deletes old expired or revoked token rows.
