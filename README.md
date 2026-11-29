# Audit Kit Bundle

[![CI](https://github.com/nowo-tech/AuditKitBundle/actions/workflows/ci.yml/badge.svg)](https://github.com/nowo-tech/AuditKitBundle/actions/workflows/ci.yml) [![Packagist Version](https://img.shields.io/packagist/v/nowo-tech/audit-kit-bundle.svg?style=flat)](https://packagist.org/packages/nowo-tech/audit-kit-bundle) [![Packagist Downloads](https://img.shields.io/packagist/dt/nowo-tech/audit-kit-bundle.svg)](https://packagist.org/packages/nowo-tech/audit-kit-bundle) [![License](https://img.shields.io/badge/license-MIT-blue.svg)](LICENSE) [![PHP](https://img.shields.io/badge/PHP-8.2%2B-777BB4?logo=php)](https://php.net) [![Symfony](https://img.shields.io/badge/Symfony-7.4%20%7C%208.0%20%7C%208.1%2B-000000?logo=symfony)](https://symfony.com) [![GitHub stars](https://img.shields.io/github/stars/nowo-tech/AuditKitBundle.svg?style=social&label=Star)](https://github.com/nowo-tech/AuditKitBundle) [![Coverage](https://img.shields.io/badge/Coverage-100%25-brightgreen)](#tests-and-coverage)

> ⭐ **Found this useful?** Install from [Packagist](https://packagist.org/packages/nowo-tech/audit-kit-bundle) and give the repo a star on GitHub.

Symfony + Doctrine bundle for **automatic auditing fields** on any opt-in entity:
| Field | Set on |
| ----- | ------ |
| `createdAt` / `updatedAt` | `prePersist` + `preUpdate` (timestamps only on update) |
| `createdBy` / `updatedBy` | When an authenticated user is present (nullable in CLI) |
Complements [`nowo-tech/user-kit-bundle`](https://github.com/nowo-tech/UserKitBundle) (account state / presence) and [`nowo-tech/auth-kit-bundle`](https://github.com/nowo-tech/AuthKitBundle) (auth flows).

![FrankenPHP Friendly Worker Mode](docs/images/frankenphp-friendly.png)

This bundle is **FrankenPHP worker mode friendly**, including the strict case where the kernel is **not** reset between requests. See [docs/FRANKENPHP-WORKER-AUDIT.md](docs/FRANKENPHP-WORKER-AUDIT.md).

<table>
  <tr>
    <td align="center" width="50%">
      <img src="docs/images/demo/timeline.webp" alt="Action log timeline with actor and subject avatars, a broken picture falling back to initials" />
      <br /><sub>Action log timeline — actor and subject avatars from one resolver call</sub>
    </td>
    <td align="center" width="50%">
      <img src="docs/images/demo/audit-fields.webp" alt="Demo entities with automatic created and updated audit columns" />
      <br /><sub>Audit fields — blame and timestamps filled on persist</sub>
    </td>
  </tr>
</table>

## Features

- Optional traits: `TimestampableTrait`, `BlameableTrait`, `AuditableTrait`
- Public opaque UUID: `PublicUuidInterface` + `PublicUuidTrait`, filled on `prePersist` by `PublicUuidListener` (UUID v7)
- Append-only `CreatedAtImmutableTrait` (non-null `createdAt`)
- `SqlLike` helper: escape `LIKE` input with an `ESCAPE '\'` clause that behaves the same on MySQL and SQLite
- `SqlFulltext` helper: DQL text search with MySQL / MariaDB `FULLTEXT` (`MATCH … AGAINST` boolean prefix query, InnoDB token rules) and an escaped `LIKE` fallback elsewhere, plus result snippets
- `KeysetDelete` helper: delete matching rows in short primary-key batches (portable DBAL, keyset over the id)
- Doctrine entity listener (`prePersist` / `preUpdate`)
- **Action log** (opt-in): `AbstractActionLog` mapped superclass, `ActionLogRecorder`, filterable repository with keyset purge, `nowo:audit-kit:action-log:purge` and an optional Twig timeline — maps onto existing tables with no migration
- **Traceability** (since 2.2, opt-in): one correlation id per request, message or command
  ([nowo-tech/correlation-contract](https://github.com/nowo-tech/correlation-contract)) on every action log row, in log
  records, on outgoing HTTP requests and across Messenger; masked, size-bounded before → after `changes`; `caused_by`;
  a timeline contract other packages contribute to
- **Named profiles** — separate field mapping and flags per user entity (`User`, `Admin`, …) with O(1) class resolution
- Configurable property names and `user_class`
- Per-entity opt-out via `#[Auditable(enabled: false)]`
- Guest / CLI safe — blame fields stay `null` without errors

## Quick start

```bash
composer require nowo-tech/audit-kit-bundle
```

```yaml
# config/packages/nowo_audit_kit.yaml
nowo_audit_kit:
    default_profile: default
    profiles:
        default:
            user_class: App\Entity\User
```

The legacy flat layout (`user_class` at root) remains supported. See [Configuration](docs/CONFIGURATION.md).

```php
use Nowo\AuditKitBundle\Model\AuditableTrait;

class Article
{
    use AuditableTrait;
}
```

## Requirements

- PHP 8.2+
- Symfony 7.4 | 8.x
- Doctrine ORM 2.15+ | 3.x

## Demo

```bash
make -C demo/symfony8 up   # http://localhost:8013 (default PORT)
```

Each demo persists entities with automatic audit columns (see `demo/symfony8/src/Entity/Article.php` and `LegacyRecord.php` for audited vs opt-out). See [demo/symfony8/README.md](demo/symfony8/README.md) and [docs/DEMO-FRANKENPHP.md](docs/DEMO-FRANKENPHP.md) for FrankenPHP setup (including **worker mode** for production).

## Development

```bash
make up
make test-coverage
make release-check
```

## Documentation

- [Installation](docs/INSTALLATION.md)
- [Configuration](docs/CONFIGURATION.md)
- [Usage](docs/USAGE.md) ([Standard host](docs/USAGE.md#standard-host), [DDD host](docs/USAGE.md#ddd-host), [action log flush mode](docs/USAGE.md#action-log-flush-mode-since-115))
- [Contributing](docs/CONTRIBUTING.md)
- [Code of Conduct](CODE_OF_CONDUCT.md)
- [Changelog](docs/CHANGELOG.md)
- [Upgrading](docs/UPGRADING.md)
- [Concurrency (REQ-RUNTIME-003)](docs/CONCURRENCY.md)
- [Hash chain (tamper-evident action log)](docs/SEALING.md)
- [Release](docs/RELEASE.md)
- [Security](docs/SECURITY.md)
- [Engram](docs/ENGRAM.md)
- [Spec-driven development](docs/SPEC-DRIVEN-DEVELOPMENT.md)
- [GitHub Spec Kit](docs/SPEC-KIT.md)

### Additional documentation

- [GitHub Actions CI requirements](docs/GITHUB_CI.md)
- [PSR evaluation (REQ-CS-007)](docs/PSR.md)
- [Demo with FrankenPHP](docs/DEMO-FRANKENPHP.md)
- [Product spec](specs/001-baseline/spec.md)
- [Code inventory](specs/001-baseline/code-inventory.md)
- [Doctrine helpers spec](specs/002-doctrine-helpers/spec.md)
- [Action log spec](specs/003-action-log/spec.md)
- [Keyset delete spec](specs/004-keyset-delete/spec.md)
- [Full-text search spec](specs/005-sql-fulltext/spec.md)

## Tests and coverage

- Tests: PHPUnit (unit + integration)
- PHP: 100%
- TS/JS: N/A
- Python: N/A

**Compatibility:** PHP 8.2+ · Symfony 7.4 / 8.0 / 8.1 (CI matrix).

## License

MIT — see [LICENSE](LICENSE).

## Package

- **Composer:** `nowo-tech/audit-kit-bundle`
- **Config root:** `nowo_audit_kit`
