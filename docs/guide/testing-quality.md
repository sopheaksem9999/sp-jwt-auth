---
title: "Testing and Quality"
description: "Local verification commands for sopheak/sp-jwt-auth."
---

# Testing and Quality

The package uses Orchestra Testbench, PHPUnit, Pun, PHPStan, and Rector.

## Install Dependencies

```bash
composer install
pun_installer=$(mktemp)
curl -fsSL https://punphp.com/install -o "$pun_installer" && sh "$pun_installer" v0.4.7
rm -f "$pun_installer"
export PATH="$HOME/.pun/bin:$PATH"
```

## Run Tests

```bash
composer test
```

Run a focused test:

```bash
composer test -- --filter OAuthServerTest
```

## Static Analysis

```bash
composer analyse
```

## Formatting and Linting

```bash
composer format-check
composer format
composer lint
composer rector:check
```

## Full Gate

```bash
composer quality
```

The gate checks PSR-12 formatting with Pun, checks for new Pun lint findings, runs Rector in dry-run mode, runs PHPStan, and runs PHPUnit. CI runs it on PHP 8.3, 8.4, and 8.5.
