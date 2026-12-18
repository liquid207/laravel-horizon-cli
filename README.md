# Laravel Horizon CLI

一个 k9s 风格的 Laravel Horizon 终端界面：直接复用 Horizon 的 Repository contracts 读取 Redis 数据，在终端中查看队列、Supervisor、任务、失败任务、Batch、指标和监控 Tag，并支持重试/删除失败任务、暂停/恢复 Supervisor。

## 环境要求

- PHP >= 8.2
- Laravel 11 / 12 / 13
- 已安装并启用 `laravel/horizon`（数据来自 Horizon 使用的 Redis key）

## 安装

本地路径引入（开发中）：

```json
{
    "repositories": [
        {
            "type": "path",
            "url": "../laravel-horizon-cli"
        }
    ],
    "require": {
        "shuai/laravel-horizon-cli": "*"
    }
}
```

发布后可改为 `composer require shuai/laravel-horizon-cli`。Service Provider 通过 Laravel 自动发现注册，无需手动配置。

可选发布配置文件：

```bash
php artisan vendor:publish --tag="laravel-horizon-cli-config"
```

```php
// config/horizon-cli.php
return [
    'refresh_interval' => 5,
];
```

## 使用

```bash
php artisan horizon:cli
php artisan horizon:cli --interval=2
php artisan horizon:cli --once
```

- `--interval=秒`：自动刷新间隔，最小 1 秒，优先于配置文件
- `--once`：输出一次纯文本 Overview 后退出；非交互环境（如 CI、管道重定向）下也会自动使用该模式

### 页面

| 按键 | 页面 | 内容 |
| --- | --- | --- |
| `1` | Overview | Horizon 状态、任务数、等待时间概览、队列负载与 Master 列表 |
| `2` | Queues | 队列长度、进程数、等待时间与拆分队列 |
| `3` | Supervisors | Master / Supervisor 运行状态、进程分布与未启动的 provisioning 配置 |
| `4` | Jobs | 任务列表，按 `←/→` 切换 Pending / Recent / Completed / Silenced |
| `5` | Failed Jobs | 失败任务列表，支持重试与删除 |
| `6` | Batches | Job Batch 进度与状态 |
| `7` | Metrics | Jobs / Queues 吞吐量与运行时间，按 `←/→` 切换，Enter 查看快照历史 |
| `8` | Monitoring | 已监控 Tag 及近期/失败任务数量，Enter 查看关联任务 |

### 键位

| 按键 | 作用 |
| --- | --- |
| `j` / `k`，`↑` / `↓` | 移动选择或滚动 |
| `g` / `G` | 跳到顶部 / 底部 |
| `PgUp` / `PgDn`，`Ctrl+U` / `Ctrl+D` | 按页滚动 |
| `Enter` | 打开详情 |
| `Esc` | 返回上级 / 清空过滤 / 取消确认 |
| `/` | 过滤当前列表（实时生效） |
| `1`-`8`，`Tab` / `Shift+Tab` | 切换页面 |
| `←` / `→` | 切换任务类型、指标类型，或在列表页切换页面 |
| `r` | 立即刷新 |
| `?` | 快捷键与命令帮助 |
| `q` / `Ctrl+C` | 退出 |

页面动作（均需 `y` 确认，`n` 或 `Esc` 取消）：

| 按键 | 页面 | 作用 |
| --- | --- | --- |
| `R` | Failed Jobs 或失败任务详情 | 重试失败任务 |
| `d` | Failed Jobs 或失败任务详情 | 删除失败任务记录 |
| `p` | Supervisors 或 Supervisor 详情 | 暂停 / 恢复 Supervisor |

### 命令面板

按 `:` 打开命令面板：

| 命令 | 作用 |
| --- | --- |
| `overview`（`ov`、`dashboard`、`home`） | 打开 Overview |
| `queues` | 打开队列列表 |
| `supervisors`（`masters`） | 打开 Supervisor 列表 |
| `jobs [pending\|recent\|completed\|silenced]` | 打开任务列表并可选切换类型 |
| `failed` | 打开失败任务列表 |
| `batches` | 打开 Batch 列表 |
| `metrics [jobs\|queues]` | 打开指标页面并可选切换类型 |
| `tags`（`monitoring`） | 打开监控 Tag 列表 |
| `refresh` | 重新加载当前页面 |
| `help` | 打开帮助 |
| `quit` | 退出 |

## 开发

```bash
composer test
composer analyse
composer format
```
