# AGENTS.md — sp-jwt-auth

## Identity

- **Package:** `sopheak/sp-jwt-auth` (composer.json), namespace `Sopheak\JwtAuth\`, provider `CoreSpJwtAuthServiceProvider`
- **Stack:** PHP 8.3+, Laravel 12+/13+, `firebase/php-jwt`, Orchestra Testbench 10+/11+
- **Database:** SQLite, MySQL, PostgreSQL — use Laravel schema builder, avoid DB-specific SQL

## State

- `src/` has real code (Console, Contracts, DTO, Events, Guards, Http, Models, Security, Services, Signing, Support, Testing, Traits)
- `tests/` has Unit + Feature tests + TestCase base class; `tests/Fixtures/keys/*.pem` are committed test-only keys
- Active branch is `develop`; `main` is the release branch (CI runs `composer quality` on both, PHP 8.3/8.4/8.5)
- Version is bumped in lockstep across `VERSION` and `CHANGELOG.md` (currently 1.0.0); `composer.json` has no `version` field — Packagist derives it from git tags, and `composer validate --strict` rejects the field
- `composer.lock` is gitignored — installs float on latest deps (CI runs `composer update`)

## Commands

| Action | Command | Notes |
|---|---|---|
| Test | `composer test` or `vendor/bin/phpunit` | Use `--filter=<TestClass>` to run one |
| Static analysis | `composer analyse` | Runs `phpstan analyse src tests`; **no phpstan.neon exists — runs at PHPStan level 0 defaults** (larastan installed but not wired up) |
| Format | `composer format` | Pun 0.4.7 with the PSR-12 preset |
| Format check | `composer format-check` | Runs `pun format --test --no-cache` |
| Lint | `composer lint` | Runs `pun lint --no-cache` and checks for new findings |
| Rector | `composer rector:check` | Dry-run on `src/` and `tests/`; use `composer rector:fix` to apply Rector rules |
| Quality gate | `composer quality` | Pun format check → Pun lint → Rector dry-run → PHPStan → PHPUnit |

Install Pun 0.4.7 using the instructions in [CONTRIBUTING.md](CONTRIBUTING.md) before running the quality gate.

Package Artisan commands (canonical `sp-jwt:` prefix, matching sp-jwt-go/sp-jwt-rust; the old `sp-jwt-auth:<name>` names stay registered as deprecated aliases, so never remove them without a major release): `sp-jwt:install --keys`, `sp-jwt:setup --keys`, `sp-jwt:keys`, `sp-jwt:jwks`, `sp-jwt:prune`, `sp-jwt:validate [--fix] [--json]`, `sp-jwt:boost`, `sp-jwt:agent [--force|--skill|--rules|--mcp]`, `sp-jwt:mcp`.

## Testing

- Orchestra Testbench — not a full Laravel app. No `.env` needed (phpunit.xml.dist sets SQLite `:memory:` + SP_JWT env vars).
- `tests/TestCase.php` is the base; extend it in tests.
- Run one class: `composer test -- --filter TokenIssueValidateTest`.
- `tests/Fixtures/keys/*.pem` are committed **test-only** RSA keys; real `*.key`/`*.pem` files are gitignored — never commit real keys.

## Naming (`sp-jwt` vs `sp-jwt-auth`)

The package names itself `sp-jwt`: config key and file (`config/sp-jwt.php`, `config('sp-jwt.*')`), publish tags (`sp-jwt-config`, `sp-jwt-migrations`), MCP server key, agent asset names, and text. `ConfigNamespace::merge()` keeps old host `sp-jwt-auth` config working (precedence: defaults < legacy < `sp-jwt`) and mirrors the result to the legacy key. Kept on purpose (do not rename without a major release): the composer name `sopheak/sp-jwt-auth`, repo/docs/npm names, namespace and provider class names, the `sp-jwt-auth:*` command aliases, legacy publish tags, the JWKS URL path, route name `sp-jwt-auth.jwks`, event `sp-jwt-auth.otp.created`. `LegacyNameAllowListTest` fails if a new `sp-jwt-auth` mention appears in shipped code outside this list.

## Key Conventions

- Never use `APP_KEY` as JWT signing key.
- Never log tokens, secrets, or private keys.
- Never put tokens, secrets, or client data in task-progress artifacts (todo items, session summaries, compaction summaries, commit messages) — same rule as logs; `share` is disabled in `opencode.json` for this reason.
- Hash refresh tokens with HMAC + stored `hash_key_id`; use timing-safe comparisons.
- Refresh rotation inside a DB transaction (detect reuse).
- User ownership via `user_type` + `user_id` (polymorphic), not foreign keys.
- Use DTOs for service boundaries, not response helpers.
- Use named arguments for type/DTO constructors.

## Instruction Files

These live in `.opencode/rules/` (local, gitignored — not shipped with the package) and are loaded via `opencode.json`:

- `.opencode/rules/coding-standards.md` — security rules, package conventions, testing expectations
- `.opencode/rules/architecture.md` — core flow, storage tables, security boundaries
- `.opencode/rules/project-context.md` — repo map, implemented scope (v1.0 Core JWT → v2.1 OAuth), non-goals
- `.opencode/rules/commands.md` — full command list with examples

## Client-side / Boot

- `boot.json` — machine-readable install/setup/verify steps for Laravel Boot and other agents scaffolding client apps. No skill/agent assets are auto-added on install.
- `guidelines/sp-jwt.md` — agent guidelines; installs into client `.agents/rules/` via `sp-jwt:agent`.
- `skills/sp-jwt/SKILL.md` — agentskills.io-format skill; installs into client `.agents/skills/` via `sp-jwt:agent`.
- `docs/client-install.md` — step-by-step client installation guide for agents (publish, configure, migrate, validate, User model trait, optional modules).
- `sp-jwt:boost` — merges the MCP server into the client's `.mcp.json` and runs setup validation (Laravel Boost integration).
- `sp-jwt:agent` — on-demand install of the agent skill, rules, and MCP entry into the client (`.agents/skills/`, `.agents/rules/`, `.mcp.json`).
- `sp-jwt:mcp` — MCP stdio server (read-only `validate`, `jwks`, `config` tools; secrets never exposed).
- Optional `first_factor_otp` module — `FirstFactorOtpBroker` + `FirstFactorUserResolver` contract + `routes/otp.php` (config-gated).
- Optional `token_endpoints` module — `routes/token.php` (`POST /auth/token/refresh`, `POST /auth/token/revoke`, config-gated).

## Memory

- Scope: `sp-jwt-auth`

<!-- trail:start -->
## Trail — repo context graph

This repo is indexed in `.trail/cache/`: small linked markdown nodes that explain each
system and carry exact file:line spans, kept in sync with the code through git.

For ANY task here — understanding how something works, finding where code lives,
or scoping a change — get context from the graph before grepping or opening
source files. Re-ask freely (it's cheap) and reuse literal identifiers you
already have (symbol, error string, file name) as the query. New to this repo?
Run `trail map` first — a token-budgeted orientation (dir clusters, hubs,
hotspots), no LLM, no key.

- Run `trail ask "<your question>" --source` → ranked nodes with the relevant
  code spans inlined (each hit's ≤8-line crux by default; `--full` for whole
  definitions when the crux isn't enough). Match the tool to the task shape:
  for understanding or editing, the top node IS the answer — cite its
  `covers:` file:line spans and edit straight from `--source`. For
  exhaustive tasks ("every occurrence / every caller of this pattern"), ranked
  results are top-N, not complete — run `trail grep "<literal>"` instead
  (exhaustive over indexed files, grouped by enclosing symbol), falling back
  to raw `grep -rn` only for unindexed files.
- `trail skeleton <file>` → every definition's signature + span, ~10× cheaper
  than reading the file; use it to skim an API surface.
- `trail callers <symbol>` gives precomputed, exact edges — who calls this.
  Add `--direction out` for what it calls, or `--depth N` to walk
  transitively for the full blast radius. For structural questions, skip
  ranking and use this directly.
- Or browse: `.trail/cache/INDEX.md` lists every node; follow the links.
- Monorepos and folders of multiple repos rank fairly across sub-projects —
  hits carry `[scope/]` labels naming which one they're from. Narrow with
  `trail ask "<task>" --in <scope>/` once you know where you're working.

If a returned span is truncated ("+N more lines"), open the file at that exact
range before finalizing. Only open source files when a node genuinely lacks a
needed detail, and then at the exact file:line the node points to — never
re-read whole files.

After big code changes, refresh the graph with `trail build` (deterministic,
no API key, $0).
<!-- trail:end -->

- Automated error triage: .agents/rules/clef-auto-triage.md — automated bug diagnosis and severity classification (P0–P3) via Clef.
