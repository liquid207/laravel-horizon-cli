# Changelog

All notable changes to `laravel-horizon-cli` will be documented in this file.

## [1.0.0] - 2026-12-21

Initial release.

### Added

- k9s-style terminal UI for Laravel Horizon that reads data directly through Horizon's repository contracts.
- Eight pages aligned with the Horizon Web UI: Dashboard, Monitoring, Metrics, Batches, Pending Jobs, Completed Jobs, Silenced Jobs, and Failed Jobs.
- Dashboard with Horizon status, job and failure statistics, max wait time, runtime, throughput, current workload, and supervisors grouped by master.
- Monitoring with add/stop tag actions, confirmation prompts, and tag detail views with Recent/Failed tabs and pagination.
- Metrics with explicit `Jobs` / `Queues` sub-tabs, `←/→` switching, throughput and runtime data, and snapshot history.
- Batches with server-side name/ID search, cursor pagination, batch details, failed jobs, and batch failure retry.
- Job list filtering, pagination, and previews with delayed markers, tags, payload data, exception/context details, and retry history.
- Failed job actions: retry, forget, jump to the owning batch, and jump to the original failed job via `retry_of`.
- Keyboard navigation (`j`/`k`, arrows, `g`/`G`, `PgUp`/`PgDn`, `Ctrl+U`/`Ctrl+D`), page shortcuts (`1`-`8`, `Tab`/`Shift+Tab`), and contextual k9s-style key hints.
- Command palette (`:`) for page navigation, refresh, help, and quit commands.
- CLI options `--interval=<seconds>` and `--once`, with automatic plain-text Dashboard fallback in non-interactive environments.
- Publishable `config/horizon-cli.php` with configurable `refresh_interval`.
- 256-color ANSI rendering with `NO_COLOR` and `TERM=dumb` support.
- Confirmation flow (`y`/`n`) for mutating actions and return-stack navigation for nested detail views.
- PHP namespace `CyanRock\LaravelHorizonCli`.
- Bilingual Chinese/English README documentation.
- Support for PHP 8.2+, Laravel 11/12/13, and `laravel/horizon` 5.20+.
- Strict types across source and tests, PHPStan level max, Pint formatting, and a PHP/Laravel version CI matrix.

### Fixed

- Removed empty padding from `--once` plain-text Dashboard output.
