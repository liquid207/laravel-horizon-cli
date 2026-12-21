# Laravel Horizon CLI

中文 | [English](README.en.md)

一个 k9s 风格的 Laravel Horizon 终端界面：功能模块对齐 Horizon Web UI，直接复用 Horizon 的 Repository contracts 读取 Redis 数据，在终端中查看 Dashboard、Monitoring、Metrics、Batches、Pending / Completed / Silenced / Failed Jobs，并支持任务预览、Tag 监控、失败任务重试/删除、Batch 重试等操作。

## 环境要求

- PHP >= 8.2
- Laravel 11 / 12 / 13
- 已安装并启用 `laravel/horizon`（数据来自 Horizon 使用的 Redis key）

## 安装

```bash
composer require cyanrock/laravel-horizon-cli
```

Service Provider 通过 Laravel 自动发现注册，无需手动配置。Packagist 包地址：[cyanrock/laravel-horizon-cli](https://packagist.org/packages/cyanrock/laravel-horizon-cli)。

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
- `--once`：输出一次纯文本 Dashboard 后退出；非交互环境（如 CI、管道重定向）下也会自动使用该模式

### 页面

与 Horizon Web UI 的导航顺序一致：

| 按键 | 页面 | 内容 |
| --- | --- | --- |
| `1` | Dashboard | 状态、任务/失败统计、Max Wait / Runtime / Throughput、Current Workload、按 Master 分组的 Supervisor 列表 |
| `2` | Monitoring | 已监控 Tag 及任务数量；`a` 添加监控，`x` 停止监控；Enter 查看 Tag 详情（Recent / Failed 两个 Tab，支持分页） |
| `3` | Metrics | Jobs / Queues 的吞吐量与运行时间；页面顶部显示 `Jobs` / `Queues` 子 Tab 与 `←/→` 切换提示；Enter 查看快照历史 |
| `4` | Batches | Job Batch 列表（进度、状态、创建时间）；`/` 按名称或 ID 搜索，`[` / `]` 游标分页；Enter 查看 Batch 详情与失败任务；`R` 重试 Batch 内失败任务 |
| `5` | Pending Jobs | 待处理任务列表，显示 Delayed 标记、前 3 个 Tag（超出显示 `+N more`），支持分页与 Enter 预览 |
| `6` | Completed Jobs | 最近完成任务，显示运行时间、Tag，支持分页与 Enter 预览 |
| `7` | Silenced Jobs | 被静默任务，支持分页与 Enter 预览 |
| `8` | Failed Jobs | 失败任务列表；`/` 按 Tag 搜索；`R` 重试、`d` 删除；Enter 查看失败详情（Exception / Context / Data / Recent Retries） |

### 键位

| 按键 | 作用 |
| --- | --- |
| `j` / `k`，`↑` / `↓` | 移动选择或滚动 |
| `g` / `G` | 跳到顶部 / 底部（帮助与详情中同样适用） |
| `PgUp` / `PgDn`，`Ctrl+U` / `Ctrl+D` | 按页移动或滚动 |
| `Enter` | 打开详情 / 在 Tag、Batch 详情中打开选中的任务 |
| `Esc` | 返回上级详情 / 清空过滤 / 取消输入或确认 |
| `/` | 当前页过滤；Batches 按名称/ID 服务端搜索，Failed Jobs 按 Tag 服务端搜索 |
| `1`-`8`，`Tab` / `Shift+Tab` | 切换页面 |
| `←` / `→` | 在 Metrics 页切换 Jobs / Queues，其他列表页切换上/下一页 |
| `[` / `]` | 上一页 / 下一页（Pending、Completed、Silenced、Failed、Batches，以及 Tag 详情内） |
| `r` | 立即刷新当前页 |
| `?` | 打开帮助（`j/k`、`PgUp/PgDn`、`g/G` 滚动） |
| `q` / `Ctrl+C` | 退出 |

### 页面动作

| 按键 | 页面 / 详情 | 作用 |
| --- | --- | --- |
| `a` | Monitoring | 输入 Tag 并开始监控 |
| `x` | Monitoring 或 Tag 详情 | 停止监控选中/当前 Tag（需确认） |
| `R` | Failed Jobs、失败任务预览或 Batch 详情 | 重试失败任务 / 重试 Batch 内失败任务（需确认） |
| `d` | Failed Jobs 或失败任务预览 | 删除（forget）失败任务记录（需确认） |
| `b` | 失败任务预览 | 跳转到该任务所属 Batch 详情 |
| `o` | 失败任务预览 | 跳转到 `retry_of` 指向的原始失败任务 |
| `y` / `n` | 任意确认提示 | 确认 / 取消操作 |

多级详情会保留返回栈（例如列表 → Batch / Tag 详情 → 任务预览），按 `Esc` 逐级返回。

### 命令面板

按 `:` 打开命令面板：

| 命令 | 作用 |
| --- | --- |
| `dashboard`（`overview`、`ov`、`dash`、`home`） | 打开 Dashboard |
| `monitoring`（`tags`、`tag`、`monitor`） | 打开 Monitoring |
| `metrics [jobs\|queues]` | 打开 Metrics 并可选切换类型 |
| `batches`（`batch`） | 打开 Batches |
| `pending` / `completed` / `silenced` / `failed`（`failed-jobs`） | 打开对应任务列表 |
| `jobs [pending\|completed\|silenced\|failed]` | 打开任务列表并可选切换类型 |
| `refresh`（`r`） | 重新加载当前页面 |
| `help`（`h`、`?`） | 打开帮助 |
| `quit`（`q`、`exit`） | 退出 |

## 开发

```bash
composer test
composer analyse
composer format
```

本地路径引入（开发时）：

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
