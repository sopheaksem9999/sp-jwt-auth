---
title: Pun uses PSR-12 while Rector and PHPStan remain in the quality gate
author: Sem
date: 2026-12-04
branch: spapi-95-pun
id: l-05005823
scope: repo
status: active
src: agent
touches:
  - composer.json
  - rector.php
  - ".github/workflows/main.yml"
  - pun.toml
  - pun-baseline.toml
---

## Decided
SPAPI-93 retains Rector, PHPStan, and Larastan during Pun adoption. The JWT auth package uses the PSR-12 formatter and layers Pun lint on top of the existing gate. Existing lint findings are recorded in the baseline so formatting can land without refactoring authentication code.

## Tried and ruled out
Pun 0.4.7 flagged 31 files with PSR-12 and 172 with the Laravel preset. The Laravel preset also encountered a formatter error in DeviceGrantTest.php. An unconfigured lint run does not express the Rector rules the package relies on.

## Watch out
Pun's Rector sets cover only the rules Pun implements. Keep the Rector and PHPStan checks when updating these sets. Generate a lint baseline with dependencies installed because rules can use vendor types.

Pun enforces strict types in source and tests. Rector 2.8 deprecates its unconditional strict-types rule.
