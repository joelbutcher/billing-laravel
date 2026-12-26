# Changelog

All notable changes to this package are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/). Each `0.N` release works
with `joelbutcher/billing` `^0.N`. The PHP API and the database schema may still break between the
betas, and every break is listed here with an upgrade note. From `v1.0.0` the package follows
[Semantic Versioning](https://semver.org/spec/v2.0.0.html).

Each release's notes are written once, in its GitHub release, and added here automatically when the
release is published.

## [Unreleased](https://github.com/joelbutcher/billing-laravel/compare/v0.2.0...HEAD)

## [v0.2.0](https://github.com/joelbutcher/billing-laravel/compare/v0.1.0...v0.2.0) - 2026-12-26

Moves the adapter to [`joelbutcher/billing` `v0.2.0`](https://github.com/joelbutcher/billing-php/releases/tag/v0.2.0), whose double-entry classes now live in their own package, [`joelbutcher/ledger`](https://github.com/joelbutcher/ledger-php).

### Requirements

- `joelbutcher/billing` `^0.2`, which brings in the ledger. Each `v0.N` release of this package works with `^0.N` of the core.
- PHP 8.4 or 8.5, and Laravel 13.

### Upgrading from v0.1.0

- **No migration and no config change.** Events stored through `v0.1.0` still read back.
- **Update your own imports.** If your code uses a moved class, such as `TransactionId`, `Provenance`, `JournalEntry`, `LedgerId` or `LedgerRepository`, import it from `JoelButcher\Ledger\…`. If you rebind `LedgerRepository`, bind the new interface.
- **Read billing's [upgrade note](https://github.com/joelbutcher/billing-php/releases/tag/v0.2.0).** It lists every moved class and the other PHP API changes.

**Full Changelog**: https://github.com/joelbutcher/billing-laravel/compare/v0.1.0...v0.2.0

## v0.1.0 - 2026-12-16

The first public beta of `joelbutcher/billing-laravel`: the Laravel adapter for `joelbutcher/billing`.

### Requirements

- `joelbutcher/billing` `^0.1`. Each `v0.N` release of this package works with `^0.N` of the core.
- PHP 8.4 or 8.5, and Laravel 13.

### Stability

- The PHP API and the database schema may still change between betas. Each break will be listed in the changelog.

See the README for installation, setup and known limitations.
