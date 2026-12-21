# Laravel Horizon CLI

[中文](README.md) | English

A k9s-style terminal UI for Laravel Horizon. Its feature modules mirror the Horizon web UI and read data directly through Horizon's repository contracts from Redis. View Dashboard, Monitoring, Metrics, Batches, Pending / Completed / Silenced / Failed Jobs in the terminal, with job previews, tag monitoring, failed job retry/forget, and batch retries.

## Requirements

- PHP >= 8.2
- Laravel 11 / 12 / 13
- `laravel/horizon` installed and enabled (data comes from the Redis keys used by Horizon)

## Installation

```bash
composer require cyanrock/laravel-horizon-cli
```

The service provider is registered automatically through Laravel package discovery; no manual configuration is needed. Packagist: [cyanrock/laravel-horizon-cli](https://packagist.org/packages/cyanrock/laravel-horizon-cli).

Optionally publish the config file:

```bash
php artisan vendor:publish --tag="laravel-horizon-cli-config"
```

```php
// config/horizon-cli.php
return [
    'refresh_interval' => 5,
];
```

## Usage

```bash
php artisan horizon:cli
php artisan horizon:cli --interval=2
php artisan horizon:cli --once
```

- `--interval=seconds`: auto-refresh interval, minimum 1 second, takes precedence over the config file
- `--once`: print a one-off plain-text Dashboard and exit; also used automatically in non-interactive environments (CI, piped output)

### Pages

Matches the navigation order of the Horizon web UI:

| Key | Page | Description |
| --- | --- | --- |
| `1` | Dashboard | Status, job/failure stats, Max Wait / Runtime / Throughput, Current Workload, and Supervisors grouped by Master |
| `2` | Monitoring | Monitored tags and job counts; `a` add monitor, `x` stop monitoring; Enter opens tag details (Recent / Failed tabs with pagination) |
| `3` | Metrics | Jobs / Queues throughput and runtime; explicit `Jobs` / `Queues` sub-tabs with a `←/→` switch hint at the top; Enter opens snapshot history |
| `4` | Batches | Job batches (progress, status, created time); `/` searches by name or ID, `[` / `]` cursor pagination; Enter opens batch details and failed jobs; `R` retries failed jobs in the batch |
| `5` | Pending Jobs | Pending jobs with Delayed badge and first 3 tags (`+N more` when truncated); pagination and Enter preview |
| `6` | Completed Jobs | Recently completed jobs with runtime and tags; pagination and Enter preview |
| `7` | Silenced Jobs | Silenced jobs with pagination and Enter preview |
| `8` | Failed Jobs | Failed jobs; `/` tag search; `R` retry, `d` forget; Enter opens failure details (Exception / Context / Data / Recent Retries) |

### Keybindings

| Key | Action |
| --- | --- |
| `j` / `k`, `↑` / `↓` | Move selection or scroll |
| `g` / `G` | Jump to top / bottom (also works in help and details) |
| `PgUp` / `PgDn`, `Ctrl+U` / `Ctrl+D` | Move or scroll by page |
| `Enter` | Open details / open selected job in tag and batch details |
| `Esc` | Go back / clear filter / cancel input or confirmation |
| `/` | Filter current page; server-side name/ID search on Batches, server-side tag search on Failed Jobs |
| `1`-`8`, `Tab` / `Shift+Tab` | Switch pages |
| `←` / `→` | Switch Jobs / Queues on Metrics; previous/next page on other list pages |
| `[` / `]` | Previous / next page (Pending, Completed, Silenced, Failed, Batches, and inside tag details) |
| `r` | Refresh current page immediately |
| `?` | Open help (`j/k`, `PgUp/PgDn`, `g/G` to scroll) |
| `q` / `Ctrl+C` | Quit |

### Page Actions

| Key | Page / Detail | Action |
| --- | --- | --- |
| `a` | Monitoring | Enter a tag to start monitoring |
| `x` | Monitoring or tag details | Stop monitoring the selected/current tag (with confirmation) |
| `R` | Failed Jobs, failed job preview, or batch details | Retry failed job / retry failed jobs in batch (with confirmation) |
| `d` | Failed Jobs or failed job preview | Forget failed job record (with confirmation) |
| `b` | Failed job preview | Jump to the batch that owns the job |
| `o` | Failed job preview | Jump to the original failed job referenced by `retry_of` |
| `y` / `n` | Any confirmation prompt | Confirm / cancel |

Nested details keep a return stack (for example list → Batch / Tag detail → job preview); press `Esc` to go back step by step.

### Command Palette

Press `:` to open the command palette:

| Command | Action |
| --- | --- |
| `dashboard` (`overview`, `ov`, `dash`, `home`) | Open Dashboard |
| `monitoring` (`tags`, `tag`, `monitor`) | Open Monitoring |
| `metrics [jobs\|queues]` | Open Metrics and optionally switch type |
| `batches` (`batch`) | Open Batches |
| `pending` / `completed` / `silenced` / `failed` (`failed-jobs`) | Open the corresponding job list |
| `jobs [pending\|completed\|silenced\|failed]` | Open job list and optionally switch type |
| `refresh` (`r`) | Reload current page |
| `help` (`h`, `?`) | Open help |
| `quit` (`q`, `exit`) | Quit |

## Development

```bash
composer test
composer analyse
composer format
```

Local path repository (for development):

```json
{
    "repositories": [
        {
            "type": "path",
            "url": "../laravel-horizon-cli"
        }
    ],
    "require": {
        "cyanrock/laravel-horizon-cli": "*"
    }
}
```
