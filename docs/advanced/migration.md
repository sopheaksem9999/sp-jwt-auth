---
title: "Migration Guide"
description: "Upgrading between versions of sopheak/sp-jwt-auth."
---

# Migration Guide

## Upcoming

### Config namespace renamed to `sp-jwt`

The package now reads its settings from the `sp-jwt` config key, published as `config/sp-jwt.php`, with the publish tags `sp-jwt-config` and `sp-jwt-migrations`. Nothing breaks if you do nothing:

- A host `config/sp-jwt-auth.php` and values set at boot under `sp-jwt-auth.*` keep working. Precedence, lowest to highest: package defaults, then the legacy `sp-jwt-auth` values, then the `sp-jwt` values. The `sp-jwt` value wins when both set the same top-level key; the merge is shallow per top-level key (like Laravel's `mergeConfigFrom`), so a legacy `keys` array is replaced as a whole by a `sp-jwt` `keys` array.
- The effective settings are mirrored to `config('sp-jwt-auth.*')` at boot, so host code that reads the old key still sees them. Values you change at runtime (for example `config()->set('sp-jwt-auth.x', ...)` in a test) are **not** picked up: set `sp-jwt.x` instead.
- The old tags `sp-jwt-auth-config` and `sp-jwt-auth-migrations` still work; the config tag now publishes `config/sp-jwt.php`.
- `php artisan sp-jwt:validate` prints a one-time deprecation notice (and a `deprecations` entry in `--json`) while `config/sp-jwt-auth.php` exists. Request paths never emit it.
- `SP_JWT_*` environment variables are unchanged.

To migrate: rename `config/sp-jwt-auth.php` to `config/sp-jwt.php` (or run `php artisan vendor:publish --tag=sp-jwt-config` and copy your values over), change any `config('sp-jwt-auth.…')` calls to `config('sp-jwt.…')`, and if you published the package migrations earlier, change `config('sp-jwt-auth.id_type')` to `config('sp-jwt.id_type')` in your copies (the mirror keeps the old call working in the meantime).

Agent assets follow the rename: `sp-jwt:agent` installs `.agents/rules/sp-jwt.md` and `.agents/skills/sp-jwt/SKILL.md` and moves files installed under the old `sp-jwt-auth` names (your edits are kept; `--force` overwrites and removes the old file). `sp-jwt:boost` and `sp-jwt:agent` write the MCP server as `sp-jwt` in `.mcp.json` and migrate an existing `sp-jwt-auth` entry, never keeping both. Unchanged: the composer package `sopheak/sp-jwt-auth`, the `sp-jwt-auth:*` command aliases, the JWKS URL `/.well-known/sp-jwt-auth/jwks.json`, the route name `sp-jwt-auth.jwks` and the event `sp-jwt-auth.otp.created`.

### From v0.x to v1.0

No breaking changes are planned between current development releases and the v1.0 stable release. If any are required, they will be documented here.

## Development Releases

### 0.1.x

Initial development releases. Public API is stable for core JWT flows but may receive minor additions before v1.0.

- Package service provider: `Sopheak\JwtAuth\CoreSpJwtAuthServiceProvider`
- Guard driver: `sp-jwt`
- Config file: `config/sp-jwt-auth.php` (renamed to `config/sp-jwt.php`, see below)
