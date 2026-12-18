<?php

declare(strict_types=1);

namespace Shuai\LaravelHorizonCli\Tui;

use Closure;
use Shuai\LaravelHorizonCli\Data\HorizonActions;
use Shuai\LaravelHorizonCli\Data\HorizonData;
use Shuai\LaravelHorizonCli\Support\Format;
use Shuai\LaravelHorizonCli\Support\Value;
use Throwable;

final class Application
{
    public const PAGES = ['overview', 'queues', 'supervisors', 'jobs', 'failed', 'batches', 'metrics', 'tags'];

    public const PAGE_TITLES = [
        'overview' => 'Overview',
        'queues' => 'Queues',
        'supervisors' => 'Supervisors',
        'jobs' => 'Jobs',
        'failed' => 'Failed Jobs',
        'batches' => 'Batches',
        'metrics' => 'Metrics',
        'tags' => 'Monitoring',
    ];

    public const JOB_TYPES = ['pending', 'recent', 'completed', 'silenced'];

    public const JOB_TYPE_TITLES = [
        'pending' => 'Pending',
        'recent' => 'Recent',
        'completed' => 'Completed',
        'silenced' => 'Silenced',
    ];

    public const METRIC_KINDS = ['jobs', 'queues'];

    private string $page = 'overview';

    private string $jobsType = 'recent';

    private string $metricsType = 'jobs';

    /**
     * @var array<string, int>
     */
    private array $selection = [];

    /**
     * @var array<string, int>
     */
    private array $scroll = [];

    /**
     * @var array<string, string>
     */
    private array $filters = [];

    /**
     * @var array<string, mixed>
     */
    private array $cache = [];

    /**
     * @var array<string, string|null>
     */
    private array $errors = [];

    /**
     * @var array<string, mixed>|null
     */
    private ?array $detail = null;

    private bool $showHelp = false;

    private int $helpScroll = 0;

    private ?string $inputMode = null;

    private string $input = '';

    /**
     * @var array<string, mixed>|null
     */
    private ?array $confirm = null;

    /**
     * @var array{type: string, message: string, at: float}|null
     */
    private ?array $flash = null;

    private bool $quit = false;

    private int $lastListPageSize = 10;

    private int $overviewMaxScroll = 0;

    private int $detailMaxScroll = 0;

    private int $helpMaxScroll = 0;

    private ?float $lastRefreshedAt = null;

    /**
     * @var Closure(): float
     */
    private Closure $clock;

    public function __construct(
        private HorizonData $data,
        private HorizonActions $actions,
        private int $refreshInterval = 5,
        ?callable $clock = null,
    ) {
        $this->refreshInterval = max(1, $refreshInterval);
        $this->clock = $clock !== null
            ? static fn (): float => Value::float($clock())
            : static fn (): float => microtime(true);
    }

    public function boot(): void
    {
        $this->refresh();
    }

    public function refresh(): void
    {
        $key = $this->stateKey();

        try {
            $data = match ($this->page) {
                'overview' => ['stats' => $this->data->overview(), 'queues' => $this->data->queues()],
                'queues' => $this->data->queues(),
                'supervisors' => $this->data->supervisors(),
                'jobs' => $this->data->jobs($this->jobsType),
                'failed' => $this->data->jobs('failed'),
                'batches' => $this->data->batches(),
                'metrics' => $this->data->metrics($this->metricsType),
                'tags' => $this->data->tags(),
                default => null,
            };

            $this->cache[$key] = $data;
            $this->errors[$key] = null;
        } catch (Throwable $exception) {
            $this->errors[$key] = $exception->getMessage();
        }

        $this->lastRefreshedAt = $this->now();
        $this->clampSelection();
    }

    public function refreshInterval(): int
    {
        return $this->refreshInterval;
    }

    public function page(): string
    {
        return $this->page;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function detail(): ?array
    {
        return $this->detail;
    }

    public function shouldQuit(): bool
    {
        return $this->quit;
    }

    public function handleKey(Key $key): void
    {
        if ($this->quit) {
            return;
        }

        if ($key->name === 'ctrl+c') {
            $this->quit = true;

            return;
        }

        if ($this->confirm !== null) {
            $this->handleConfirmKey($key);

            return;
        }

        if ($this->inputMode !== null) {
            $this->handleInputKey($key);

            return;
        }

        if ($this->showHelp) {
            $this->handleHelpKey($key);

            return;
        }

        if ($this->detail !== null) {
            $this->handleDetailKey($key);

            return;
        }

        $this->handleListKey($key);
    }

    /**
     * @return list<string>
     */
    public function render(int $width, int $height): array
    {
        $width = max(20, $width);
        $height = max(5, $height);

        if ($this->showHelp) {
            return $this->renderHelp($width, $height);
        }

        if ($this->detail !== null) {
            return $this->renderDetail($width, $height);
        }

        return $this->renderMain($width, $height);
    }

    private function handleConfirmKey(Key $key): void
    {
        if ($key->is('y') || $key->is('Y')) {
            $this->executeConfirm();

            return;
        }

        if ($key->is('n') || $key->is('N') || $key->name === 'esc') {
            $this->confirm = null;
        }
    }

    private function handleInputKey(Key $key): void
    {
        if ($key->name === 'esc') {
            $this->inputMode = null;
            $this->input = '';
            $this->clampSelection();

            return;
        }

        if ($key->name === 'enter') {
            $mode = $this->inputMode;
            $value = $this->input;
            $this->inputMode = null;
            $this->input = '';

            if ($mode === 'filter') {
                $stateKey = $this->stateKey();
                $this->filters[$stateKey] = trim($value);
                $this->selection[$stateKey] = 0;
                $this->scroll[$stateKey] = 0;
                $this->clampSelection();
            } elseif ($mode === 'command') {
                $this->executeCommand($value);
            }

            return;
        }

        if ($key->name === 'backspace') {
            $length = mb_strlen($this->input, 'UTF-8');
            $this->input = mb_substr($this->input, 0, max(0, $length - 1), 'UTF-8');
            $this->onFilterInputChanged();

            return;
        }

        if ($key->name === 'ctrl+u') {
            $this->input = '';
            $this->onFilterInputChanged();

            return;
        }

        if ($key->name === 'char') {
            $this->input .= $key->text;

            if (mb_strlen($this->input, 'UTF-8') > 200) {
                $this->input = mb_substr($this->input, 0, 200, 'UTF-8');
            }

            $this->onFilterInputChanged();
        }
    }

    private function onFilterInputChanged(): void
    {
        if ($this->inputMode !== 'filter') {
            return;
        }

        $stateKey = $this->stateKey();
        $this->selection[$stateKey] = 0;
        $this->scroll[$stateKey] = 0;
        $this->clampSelection();
    }

    private function handleHelpKey(Key $key): void
    {
        if ($key->name === 'esc' || $key->is('?') || $key->name === 'enter') {
            $this->showHelp = false;

            return;
        }

        if ($key->is('q')) {
            $this->quit = true;

            return;
        }

        $pageSize = max(1, $this->lastListPageSize);

        if ($key->name === 'up' || $key->is('k')) {
            $this->helpScroll = max(0, $this->helpScroll - 1);
        } elseif ($key->name === 'down' || $key->is('j')) {
            $this->helpScroll += 1;
        } elseif ($key->name === 'pgup' || $key->name === 'ctrl+u') {
            $this->helpScroll = max(0, $this->helpScroll - $pageSize);
        } elseif ($key->name === 'pgdn' || $key->name === 'ctrl+d') {
            $this->helpScroll += $pageSize;
        } elseif ($key->name === 'home' || $key->is('g')) {
            $this->helpScroll = 0;
        } elseif ($key->name === 'end' || $key->is('G')) {
            $this->helpScroll = $this->helpMaxScroll;
        }
    }

    private function handleDetailKey(Key $key): void
    {
        if ($this->detail === null) {
            return;
        }

        if ($key->name === 'esc') {
            $this->detail = null;

            return;
        }

        if ($key->is('q')) {
            $this->quit = true;

            return;
        }

        if ($key->is('R')) {
            $this->requestJobAction('retry');

            return;
        }

        if ($key->is('d')) {
            $this->requestJobAction('forget');

            return;
        }

        if ($key->is('p')) {
            $this->requestSupervisorToggle();

            return;
        }

        $pageSize = max(1, $this->lastListPageSize);

        if ($key->name === 'up' || $key->is('k')) {
            $this->scrollDetail(-1);
        } elseif ($key->name === 'down' || $key->is('j')) {
            $this->scrollDetail(1);
        } elseif ($key->name === 'pgup' || $key->name === 'ctrl+u') {
            $this->scrollDetail(-$pageSize);
        } elseif ($key->name === 'pgdn' || $key->name === 'ctrl+d') {
            $this->scrollDetail($pageSize);
        } elseif ($key->name === 'home' || $key->is('g')) {
            $this->detail['scroll'] = 0;
        } elseif ($key->name === 'end' || $key->is('G')) {
            $this->detail['scroll'] = $this->detailMaxScroll;
        }
    }

    private function handleListKey(Key $key): void
    {
        if ($key->is('q')) {
            $this->quit = true;

            return;
        }

        if ($key->is('?')) {
            $this->showHelp = true;
            $this->helpScroll = 0;

            return;
        }

        if ($key->is(':')) {
            $this->inputMode = 'command';
            $this->input = '';

            return;
        }

        if ($key->is('/')) {
            if ($this->page === 'overview') {
                $this->flashMessage('info', 'Filter is not available on Overview.');

                return;
            }

            $this->inputMode = 'filter';
            $this->input = $this->filters[$this->stateKey()] ?? '';

            return;
        }

        if ($key->is('r')) {
            $this->refresh();
            $this->flashMessage('info', 'Refreshed.');

            return;
        }

        if ($key->is('R')) {
            $this->requestJobAction('retry');

            return;
        }

        if ($key->is('d')) {
            $this->requestJobAction('forget');

            return;
        }

        if ($key->is('p')) {
            $this->requestSupervisorToggle();

            return;
        }

        if ($key->name === 'tab') {
            $this->cyclePage(1);

            return;
        }

        if ($key->name === 'shift+tab') {
            $this->cyclePage(-1);

            return;
        }

        if ($key->name === 'left' || $key->name === 'right') {
            $delta = $key->name === 'left' ? -1 : 1;

            if ($this->page === 'jobs') {
                $this->cycleJobType($delta);
            } elseif ($this->page === 'metrics') {
                $this->cycleMetricKind($delta);
            } else {
                $this->cyclePage($delta);
            }

            return;
        }

        if ($key->name === 'char' && ctype_digit($key->text)) {
            $index = (int) $key->text - 1;

            if (isset(self::PAGES[$index])) {
                $this->navigateTo(self::PAGES[$index]);
            }

            return;
        }

        if ($key->name === 'enter') {
            $this->openDetail();

            return;
        }

        if ($key->name === 'esc') {
            $stateKey = $this->stateKey();

            if (($this->filters[$stateKey] ?? '') !== '') {
                $this->filters[$stateKey] = '';
                $this->selection[$stateKey] = 0;
                $this->scroll[$stateKey] = 0;
                $this->clampSelection();
            }

            return;
        }

        $pageSize = max(1, $this->lastListPageSize);
        $movement = match (true) {
            $key->name === 'up' || $key->is('k') => -1,
            $key->name === 'down' || $key->is('j') => 1,
            $key->name === 'pgup' || $key->name === 'ctrl+u' => -$pageSize,
            $key->name === 'pgdn' || $key->name === 'ctrl+d' => $pageSize,
            default => null,
        };

        if ($movement !== null) {
            if ($this->page === 'overview') {
                $this->moveOverviewScroll($movement);
            } else {
                $this->moveSelection($movement);
            }

            return;
        }

        if ($key->name === 'home' || $key->is('g')) {
            if ($this->page === 'overview') {
                $this->scroll['overview'] = 0;
            } else {
                $this->setSelectionEdge(false);
            }

            return;
        }

        if ($key->name === 'end' || $key->is('G')) {
            if ($this->page === 'overview') {
                $this->scroll['overview'] = $this->overviewMaxScroll;
            } else {
                $this->setSelectionEdge(true);
            }
        }
    }

    private function executeConfirm(): void
    {
        $confirm = $this->confirm;

        if ($confirm === null) {
            return;
        }

        $this->confirm = null;
        $succeeded = false;
        $id = Value::string($confirm['id'] ?? '');
        $name = Value::string($confirm['name'] ?? '');
        $label = Value::string($confirm['label'] ?? $name);

        try {
            switch ($confirm['type'] ?? '') {
                case 'retry_failed':
                    $this->actions->retryFailedJob($id);
                    $this->flashMessage('success', 'Retried failed job #'.$id);
                    break;
                case 'forget_failed':
                    $this->actions->forgetFailedJob($id);
                    $this->flashMessage('success', 'Forgot failed job #'.$id);
                    break;
                case 'pause_supervisor':
                    $this->actions->pauseSupervisor($name);
                    $this->flashMessage('success', 'Paused supervisor '.$label);
                    break;
                case 'continue_supervisor':
                    $this->actions->continueSupervisor($name);
                    $this->flashMessage('success', 'Resumed supervisor '.$label);
                    break;
                default:
                    return;
            }

            $succeeded = true;
        } catch (Throwable $exception) {
            $this->flashMessage('error', $exception->getMessage());
        }

        if ($succeeded && ($confirm['close_detail'] ?? false) === true) {
            $this->detail = null;
        }

        $this->refresh();
    }

    private function requestJobAction(string $action): void
    {
        if ($this->detail !== null) {
            $detail = $this->detail;
            $row = Value::assoc($detail['row'] ?? null);

            if (! in_array($detail['kind'] ?? null, ['job', 'failed'], true) || $row === []) {
                return;
            }

            $status = Value::string($row['status'] ?? '');
            $source = Value::string($detail['source'] ?? '');

            if ($status !== 'failed' && $source !== 'failed') {
                return;
            }

            $this->confirmJobAction($action, $row, true);

            return;
        }

        if ($this->page !== 'failed') {
            return;
        }

        $row = $this->selectedRow();

        if ($row === null) {
            $this->flashMessage('warning', 'No failed job selected.');

            return;
        }

        $this->confirmJobAction($action, $row, false);
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function confirmJobAction(string $action, array $row, bool $fromDetail): void
    {
        $id = Value::string($row['id'] ?? '');

        if ($id === '') {
            return;
        }

        $short = Format::shortClass(Value::string($row['name'] ?? ''));

        $this->confirm = $action === 'retry'
            ? [
                'type' => 'retry_failed',
                'id' => $id,
                'message' => "Retry failed job #{$id} ({$short})?",
                'close_detail' => $fromDetail,
            ]
            : [
                'type' => 'forget_failed',
                'id' => $id,
                'message' => "Forget failed job #{$id} ({$short})? This cannot be undone.",
                'close_detail' => $fromDetail,
            ];
    }

    private function requestSupervisorToggle(): void
    {
        $fromDetail = false;

        if ($this->detail !== null) {
            $row = Value::assoc($this->detail['row'] ?? null);

            if (($this->detail['kind'] ?? null) !== 'supervisor' || $row === []) {
                return;
            }

            $fromDetail = true;
        } else {
            if ($this->page !== 'supervisors') {
                return;
            }

            $row = $this->selectedRow();

            if ($row === null) {
                $this->flashMessage('warning', 'No supervisor selected.');

                return;
            }
        }

        $status = Value::string($row['status'] ?? '');

        if ($status === 'inactive') {
            $this->flashMessage('warning', 'Supervisor is inactive.');

            return;
        }

        $name = Value::string($row['name'] ?? '');

        if ($name === '') {
            return;
        }

        $short = self::shortSupervisorName($name);
        $paused = $status === 'paused';

        $this->confirm = [
            'type' => $paused ? 'continue_supervisor' : 'pause_supervisor',
            'name' => $name,
            'label' => $short,
            'message' => ($paused ? 'Resume' : 'Pause')." supervisor {$short}?",
            'close_detail' => $fromDetail,
        ];
    }

    private function executeCommand(string $raw): void
    {
        $command = trim($raw);

        if ($command === '') {
            return;
        }

        $parts = preg_split('/\s+/', $command) ?: [];
        $name = strtolower((string) array_shift($parts));
        $argument = isset($parts[0]) ? strtolower((string) $parts[0]) : null;

        switch ($name) {
            case 'q':
            case 'quit':
            case 'exit':
                $this->quit = true;

                return;
            case 'help':
            case '?':
                $this->showHelp = true;
                $this->helpScroll = 0;

                return;
            case 'overview':
            case 'ov':
            case 'dashboard':
            case 'dash':
            case 'home':
                $this->navigateTo('overview');

                return;
            case 'queue':
            case 'queues':
                $this->navigateTo('queues');

                return;
            case 'supervisor':
            case 'supervisors':
            case 'master':
            case 'masters':
                $this->navigateTo('supervisors');

                return;
            case 'failed':
            case 'fail':
            case 'failed-jobs':
                $this->navigateTo('failed');

                return;
            case 'batch':
            case 'batches':
                $this->navigateTo('batches');

                return;
            case 'tag':
            case 'tags':
            case 'monitoring':
            case 'monitor':
                $this->navigateTo('tags');

                return;
            case 'refresh':
                $this->refresh();
                $this->flashMessage('info', 'Refreshed.');

                return;
            case 'jobs':
            case 'job':
                if ($argument !== null) {
                    if (! in_array($argument, self::JOB_TYPES, true)) {
                        $this->flashMessage('error', "Unknown job type: {$argument} (".implode('|', self::JOB_TYPES).')');

                        return;
                    }

                    $this->jobsType = $argument;
                }

                $this->navigateTo('jobs');

                return;
            case 'metrics':
            case 'metric':
                if ($argument !== null) {
                    if (! in_array($argument, self::METRIC_KINDS, true)) {
                        $this->flashMessage('error', "Unknown metric type: {$argument} (".implode('|', self::METRIC_KINDS).')');

                        return;
                    }

                    $this->metricsType = $argument;
                }

                $this->navigateTo('metrics');

                return;
            default:
                $this->flashMessage('error', "Unknown command: {$name}");
        }
    }

    private function navigateTo(string $page): void
    {
        if (! in_array($page, self::PAGES, true)) {
            return;
        }

        $this->page = $page;
        $this->detail = null;
        $this->flash = null;
        $this->refresh();
    }

    private function cyclePage(int $delta): void
    {
        $index = array_search($this->page, self::PAGES, true);
        $count = count(self::PAGES);
        $next = (($index === false ? 0 : $index) + $delta + $count) % $count;

        $this->navigateTo(self::PAGES[$next]);
    }

    private function cycleJobType(int $delta): void
    {
        $index = array_search($this->jobsType, self::JOB_TYPES, true);
        $count = count(self::JOB_TYPES);
        $next = (($index === false ? 0 : $index) + $delta + $count) % $count;

        $this->jobsType = self::JOB_TYPES[$next];
        $this->detail = null;
        $this->flash = null;
        $this->refresh();
    }

    private function cycleMetricKind(int $delta): void
    {
        $index = array_search($this->metricsType, self::METRIC_KINDS, true);
        $count = count(self::METRIC_KINDS);
        $next = (($index === false ? 0 : $index) + $delta + $count) % $count;

        $this->metricsType = self::METRIC_KINDS[$next];
        $this->detail = null;
        $this->flash = null;
        $this->refresh();
    }

    private function moveSelection(int $delta): void
    {
        $rows = $this->filteredRows();

        if ($rows === []) {
            return;
        }

        $key = $this->stateKey();
        $current = (int) ($this->selection[$key] ?? 0);
        $this->selection[$key] = min(max(0, $current + $delta), count($rows) - 1);
    }

    private function setSelectionEdge(bool $toEnd): void
    {
        $rows = $this->filteredRows();

        if ($rows === []) {
            return;
        }

        $key = $this->stateKey();
        $last = count($rows) - 1;
        $this->selection[$key] = $toEnd ? $last : 0;
        $this->scroll[$key] = $toEnd ? max(0, count($rows) - max(1, $this->lastListPageSize)) : 0;
    }

    private function moveOverviewScroll(int $delta): void
    {
        $current = (int) ($this->scroll['overview'] ?? 0);
        $this->scroll['overview'] = min(max(0, $current + $delta), $this->overviewMaxScroll);
    }

    private function scrollDetail(int $delta): void
    {
        if ($this->detail === null) {
            return;
        }

        $current = Value::int($this->detail['scroll'] ?? 0);
        $this->detail['scroll'] = min(max(0, $current + $delta), $this->detailMaxScroll);
    }

    private function openDetail(): void
    {
        if ($this->page === 'overview') {
            return;
        }

        $row = $this->selectedRow();

        if ($row === null) {
            return;
        }

        $detail = match ($this->page) {
            'queues' => [
                'kind' => 'queue',
                'title' => self::PAGE_TITLES['queues'].' > '.Value::string($row['name'] ?? ''),
                'row' => $row,
                'extra' => [],
            ],
            'supervisors' => [
                'kind' => 'supervisor',
                'title' => self::PAGE_TITLES['supervisors'].' > '.self::shortSupervisorName(Value::string($row['name'] ?? '')),
                'row' => $row,
                'extra' => [],
            ],
            'jobs' => [
                'kind' => 'job',
                'source' => $this->jobsType,
                'title' => self::PAGE_TITLES['jobs'].' ('.self::JOB_TYPE_TITLES[$this->jobsType].') > Job #'.Value::string($row['id'] ?? ''),
                'row' => $row,
                'extra' => [],
            ],
            'failed' => [
                'kind' => 'job',
                'source' => 'failed',
                'title' => self::PAGE_TITLES['failed'].' > Job #'.Value::string($row['id'] ?? ''),
                'row' => $row,
                'extra' => [],
            ],
            'batches' => [
                'kind' => 'batch',
                'title' => self::PAGE_TITLES['batches'].' > '.Format::shortId(Value::string($row['id'] ?? '')),
                'row' => $row,
                'extra' => [],
            ],
            'metrics' => $this->metricDetailRow($row),
            'tags' => $this->tagDetailRow($row),
            default => null,
        };

        if ($detail === null) {
            return;
        }

        $detail['scroll'] = 0;
        $this->detail = $detail;
        $this->detailMaxScroll = 0;
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function metricDetailRow(array $row): array
    {
        $kind = $this->metricsType;
        $name = Value::string($row['name'] ?? '');
        $snapshots = [];

        try {
            $snapshots = $this->data->metricSnapshots($kind, $name);
        } catch (Throwable $exception) {
            $this->flashMessage('error', $exception->getMessage());
        }

        return [
            'kind' => 'metric',
            'source' => $kind,
            'title' => self::PAGE_TITLES['metrics'].' > '.($kind === 'queues' ? 'Queues' : 'Jobs').' > '.($kind === 'jobs' ? Format::shortClass($name) : $name),
            'row' => $row,
            'extra' => ['snapshots' => $snapshots],
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function tagDetailRow(array $row): array
    {
        $tag = Value::string($row['tag'] ?? '');
        $detail = ['recent' => 0, 'failed' => 0, 'jobs' => []];

        try {
            $detail = $this->data->tagDetail($tag);
        } catch (Throwable $exception) {
            $this->flashMessage('error', $exception->getMessage());
        }

        return [
            'kind' => 'tag',
            'title' => self::PAGE_TITLES['tags'].' > '.$tag,
            'row' => $row,
            'extra' => $detail,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function selectedRow(): ?array
    {
        $rows = $this->filteredRows();

        if ($rows === []) {
            return null;
        }

        $key = $this->stateKey();
        $selected = (int) ($this->selection[$key] ?? 0);

        return $rows[$selected] ?? null;
    }

    /**
     * @return list<string>
     */
    private function renderMain(int $width, int $height): array
    {
        $contentHeight = max(0, $height - 4);
        $summary = null;

        if ($this->page === 'overview') {
            $error = $this->errors['overview'] ?? null;
            $lines = $error !== null ? $this->errorBody($error, $width) : $this->overviewLines($width);
            $maxScroll = max(0, count($lines) - $contentHeight);
            $this->overviewMaxScroll = $maxScroll;
            $offset = min(max(0, Value::int($this->scroll['overview'] ?? 0)), $maxScroll);
            $this->scroll['overview'] = $offset;
            $body = $contentHeight > 0 ? array_slice($lines, $offset, $contentHeight) : [];
            $this->lastListPageSize = max(1, $contentHeight - 2);
            $summary = $error !== null ? 'Error' : 'Updated '.Format::time($this->lastRefreshedAt);
        } else {
            $body = $this->listBody($width, $contentHeight);
            $key = $this->stateKey();
            $rows = $this->filteredRows();
            $data = $this->cache[$key] ?? null;

            if (($this->errors[$key] ?? null) !== null) {
                $summary = 'Error';
            } elseif ($this->page === 'batches' && is_array($data) && ($data['error'] ?? null) !== null) {
                $summary = 'Error';
            } elseif (in_array($this->page, ['jobs', 'failed'], true)) {
                $total = is_array($data) ? Value::int($data['total'] ?? count($rows)) : count($rows);
                $summary = count($rows).' of '.$total.' '.($this->page === 'failed' ? 'failed jobs' : 'jobs');
            } else {
                $summary = count($rows).' '.(count($rows) === 1 ? 'item' : 'items');
            }
        }

        $status = $this->statusLine($summary);
        $hints = $this->hintLine($this->activeHints('main'), $width);

        return $this->buildFrame($this->pageTitle(), $body, $hints, $status, $width, $height);
    }

    /**
     * @return list<string>
     */
    private function renderDetail(int $width, int $height): array
    {
        $detail = $this->detail;

        if ($detail === null) {
            return [];
        }

        $contentHeight = max(0, $height - 4);
        $lines = $this->detailLines($detail, $width);
        $maxScroll = max(0, count($lines) - $contentHeight);
        $this->detailMaxScroll = $maxScroll;
        $offset = min(max(0, Value::int($detail['scroll'] ?? 0)), $maxScroll);
        $this->detail['scroll'] = $offset;
        $body = $contentHeight > 0 ? array_slice($lines, $offset, $contentHeight) : [];
        $this->lastListPageSize = max(1, $contentHeight - 2);

        return $this->buildFrame(
            Value::string($detail['title'] ?? ''),
            $body,
            $this->hintLine($this->activeHints('detail'), $width),
            $this->statusLine(null),
            $width,
            $height,
        );
    }

    /**
     * @return list<string>
     */
    private function renderHelp(int $width, int $height): array
    {
        $contentHeight = max(0, $height - 4);
        $lines = $this->helpLines($width);
        $maxScroll = max(0, count($lines) - $contentHeight);
        $this->helpMaxScroll = $maxScroll;
        $offset = min(max(0, $this->helpScroll), $maxScroll);
        $this->helpScroll = $offset;
        $body = $contentHeight > 0 ? array_slice($lines, $offset, $contentHeight) : [];
        $this->lastListPageSize = max(1, $contentHeight - 2);

        return $this->buildFrame('Help', $body, $this->hintLine($this->activeHints('help'), $width), $this->statusLine(null), $width, $height);
    }

    /**
     * @param  list<string>  $body
     * @return list<string>
     */
    private function buildFrame(string $title, array $body, string $hints, ?string $status, int $width, int $height): array
    {
        $contentHeight = max(0, $height - 4);

        if (count($body) > $contentHeight) {
            $body = array_slice($body, 0, $contentHeight);
        }

        while (count($body) < $contentHeight) {
            $body[] = '';
        }

        $lines = [$this->titleBar($title, $width), $this->tabsLine()];

        foreach ($body as $line) {
            $lines[] = $line;
        }

        if ($height >= 4) {
            $lines[] = $status ?? '';
            $lines[] = $hints;
        } elseif ($height === 3) {
            $lines[] = $hints;
        }

        return array_slice($lines, 0, $height);
    }

    private function titleBar(string $title, int $width): string
    {
        $environment = Value::string(config('app.env'), 'local');
        $now = (int) $this->now();

        $left = ' Horizon > '.$environment.' > '.$title.' ';
        $right = ' '.date('H:i:s', $now).'  refresh '.$this->refreshInterval.'s ';

        return Theme::titleBar($left, $right, $width);
    }

    private function tabsLine(): string
    {
        $segments = [];

        foreach (self::PAGES as $index => $page) {
            $label = ($index + 1).' '.self::PAGE_TITLES[$page];
            $segments[] = $page === $this->page ? Theme::tabActive($label) : Theme::tab($label);
        }

        return ' '.implode(' ', $segments);
    }

    private function pageTitle(): string
    {
        return match ($this->page) {
            'jobs' => self::PAGE_TITLES['jobs'].' ('.self::JOB_TYPE_TITLES[$this->jobsType].')',
            'metrics' => self::PAGE_TITLES['metrics'].' > '.($this->metricsType === 'queues' ? 'Queues' : 'Jobs'),
            default => self::PAGE_TITLES[$this->page],
        };
    }

    /**
     * @return list<array{string, string}>
     */
    private function activeHints(string $view): array
    {
        if ($this->confirm !== null) {
            return [
                ['y', 'Confirm'],
                ['n/Esc', 'Cancel'],
            ];
        }

        if ($this->inputMode === 'filter') {
            return [
                ['Enter', 'Apply'],
                ['Esc', 'Cancel'],
                ['Ctrl+U', 'Clear'],
            ];
        }

        if ($this->inputMode === 'command') {
            return [
                ['Enter', 'Run'],
                ['Esc', 'Cancel'],
            ];
        }

        return match ($view) {
            'help' => [
                ['j/k', 'Scroll'],
                ['PgUp/PgDn', 'Page'],
                ['Esc/?', 'Close'],
                ['q', 'Quit'],
            ],
            'detail' => $this->detailHints(),
            default => $this->pageHints(),
        };
    }

    /**
     * @return list<array{string, string}>
     */
    private function detailHints(): array
    {
        $detail = $this->detail ?? [];
        $hints = [
            ['j/k', 'Scroll'],
            ['PgUp/PgDn', 'Page'],
        ];

        $kind = Value::string($detail['kind'] ?? '');

        if ($kind === 'job' && Value::string($detail['source'] ?? '') === 'failed') {
            $hints[] = ['R', 'Retry'];
            $hints[] = ['d', 'Forget'];
        }

        if ($kind === 'supervisor') {
            $hints[] = ['p', 'Pause/Resume'];
        }

        $hints[] = ['Esc', 'Back'];
        $hints[] = ['q', 'Quit'];

        return $hints;
    }

    /**
     * @return list<array{string, string}>
     */
    private function pageHints(): array
    {
        if ($this->page === 'overview') {
            return [
                ['j/k', 'Scroll'],
                ['g/G', 'Top/Bottom'],
                [':', 'Command'],
                ['r', 'Refresh'],
                ['?', 'Help'],
                ['q', 'Quit'],
            ];
        }

        $hints = [
            ['j/k', 'Move'],
            ['Enter', 'Details'],
        ];

        if (in_array($this->page, ['jobs', 'metrics'], true)) {
            $hints[] = ['←/→', 'Type'];
        }

        if ($this->page === 'failed') {
            $hints[] = ['R', 'Retry'];
            $hints[] = ['d', 'Forget'];
        }

        if ($this->page === 'supervisors') {
            $hints[] = ['p', 'Pause/Resume'];
        }

        $hints[] = ['/', 'Filter'];
        $hints[] = ['?', 'Help'];
        $hints[] = ['q', 'Quit'];
        $hints[] = [':', 'Command'];
        $hints[] = ['r', 'Refresh'];
        $hints[] = ['g/G', 'Top/Bottom'];

        return $hints;
    }

    /**
     * @param  list<array{string, string}>  $hints
     */
    private function hintLine(array $hints, int $width): string
    {
        $limit = max(0, $width - 1);
        $parts = [];
        $used = 0;

        foreach ($hints as $hint) {
            $rendered = Theme::keyHint($hint[0], $hint[1]);
            $needed = ($parts === [] ? 0 : 2) + Ansi::width($rendered);

            if ($used + $needed > $limit) {
                continue;
            }

            $parts[] = $rendered;
            $used += $needed;
        }

        return ' '.implode('  ', $parts);
    }

    private function statusLine(?string $summary): string
    {
        if ($this->confirm !== null) {
            return Theme::prompt('Confirm: ', Value::string($this->confirm['message'] ?? '').' [y/N]');
        }

        if ($this->inputMode === 'filter') {
            return Theme::prompt('Filter: ', $this->input);
        }

        if ($this->inputMode === 'command') {
            return Theme::prompt(':', $this->input);
        }

        $parts = [];
        $flash = $this->visibleFlash();

        if ($flash !== null) {
            $parts[] = Theme::flash($flash['type'], $flash['message']);
        } elseif ($summary !== null) {
            $parts[] = Theme::muted($summary);
        }

        $filter = $this->effectiveFilter();

        if ($filter !== '' && $this->page !== 'overview') {
            $parts[] = Theme::info('filter: '.$filter);
        }

        return $parts === [] ? '' : ' '.implode('  ', $parts);
    }

    /**
     * @return array{type: string, message: string, at: float}|null
     */
    private function visibleFlash(): ?array
    {
        if ($this->flash === null) {
            return null;
        }

        if ($this->now() - $this->flash['at'] > 10) {
            return null;
        }

        return $this->flash;
    }

    private function flashMessage(string $type, string $message): void
    {
        $this->flash = ['type' => $type, 'message' => $message, 'at' => $this->now()];
    }

    /**
     * @return list<string>
     */
    private function overviewLines(int $width): array
    {
        $data = $this->cache['overview'] ?? null;

        if (! is_array($data)) {
            return [' '.Theme::muted('Loading...')];
        }

        $stats = Value::assoc($data['stats'] ?? null);
        $queues = Value::rows($data['queues'] ?? null);
        $lines = [Theme::section('HORIZON STATUS')];

        $status = Value::string($stats['status'] ?? 'unknown');
        $failedJobs = Value::int($stats['failed_jobs'] ?? 0);
        $totalFailed = Value::int($stats['total_failed'] ?? 0);
        $pairs = [
            ['Status', $status, Theme::statusColor($status)],
            ['Masters', Value::string($stats['masters_count'] ?? 0).' ('.Value::string($stats['paused_masters'] ?? 0).' paused)'],
            ['Supervisors', Value::string($stats['supervisors_count'] ?? 0)],
            ['Workers', Value::string($stats['processes'] ?? 0)],
            ['Jobs / min', Value::string($stats['jobs_per_minute'] ?? 0)],
            ['Recent jobs', Value::string($stats['recent_jobs'] ?? 0)],
            ['Failed ('.$this->periodLabel(Value::int($stats['failed_period_minutes'] ?? 0)).')', (string) $failedJobs, $failedJobs > 0 ? 203 : null],
            ['Total failed', (string) $totalFailed, $totalFailed > 0 ? 203 : null],
            ['Max runtime', Value::string($stats['queue_with_max_runtime'] ?? '-')],
            ['Max throughput', Value::string($stats['queue_with_max_throughput'] ?? '-')],
            ['Wait', $this->formatWait($stats)],
        ];

        $cellWidth = max(10, intdiv($width, 2) - 1);
        $labelWidth = min(16, max(4, $cellWidth - 4));
        $valueWidth = max(0, $cellWidth - $labelWidth - 1);

        foreach (array_chunk($pairs, 2) as $chunk) {
            $line = '';

            foreach ($chunk as $pair) {
                $label = Format::pad((string) $pair[0], $labelWidth);
                $value = Format::pad((string) $pair[1], $valueWidth);
                $color = $pair[2] ?? null;
                $line .= ' '.Ansi::style($label, foreground: 244).' '.($color !== null ? Ansi::style($value, foreground: $color, bold: true) : $value);
            }

            $lines[] = $line;
        }

        $lines[] = '';
        $lines[] = Theme::section('QUEUES ('.count($queues).')');

        if ($queues === []) {
            $lines[] = '  '.Theme::muted('No queues.');
        } else {
            $columns = $this->columnsFor('queues');
            $lines = array_merge($lines, $this->tableLines(
                $columns,
                $queues,
                fn (array $row) => $this->rowCells('queues', $row),
                fn (array $row) => $this->rowColors('queues', $row),
                $width,
            ));
        }

        $masters = Value::rows($stats['masters'] ?? null);
        $lines[] = '';
        $lines[] = Theme::section('MASTERS ('.count($masters).')');

        if ($masters === []) {
            $lines[] = '  '.Theme::muted('No masters.');
        } else {
            $columns = [
                ['label' => 'MASTER', 'width' => null],
                ['label' => 'ENV', 'width' => 12],
                ['label' => 'STATUS', 'width' => 10],
                ['label' => 'PID', 'width' => 8],
                ['label' => 'SUPERVISORS', 'width' => 12],
            ];

            $lines = array_merge($lines, $this->tableLines(
                $columns,
                $masters,
                fn (array $row) => [
                    Value::string($row['name'] ?? ''),
                    Value::string($row['environment'] ?? ''),
                    Value::string($row['status'] ?? ''),
                    Value::dash($row['pid'] ?? null),
                    Value::string($row['supervisors'] ?? 0),
                ],
                fn (array $row) => [2 => Theme::statusColor(Value::string($row['status'] ?? ''))],
                $width,
            ));
        }

        return $lines;
    }

    /**
     * @return list<string>
     */
    private function listBody(int $width, int $contentHeight): array
    {
        $page = $this->page;
        $key = $this->stateKey();

        if (($this->errors[$key] ?? null) !== null) {
            return $contentHeight > 0
                ? array_slice($this->errorBody((string) $this->errors[$key], $width), 0, $contentHeight)
                : [];
        }

        if (! array_key_exists($key, $this->cache)) {
            return [' '.Theme::muted('Loading...')];
        }

        $data = $this->cache[$key];

        if ($page === 'batches' && is_array($data) && ($data['error'] ?? null) !== null) {
            return $contentHeight > 0
                ? array_slice($this->errorBody(Value::string($data['error']), $width), 0, $contentHeight)
                : [];
        }

        $availableRows = max(0, $contentHeight - 1);
        $this->lastListPageSize = max(1, $availableRows);

        if ($contentHeight <= 0) {
            return [];
        }

        $columns = $this->columnsFor($page);
        $widths = $this->resolveWidths($columns, $width);
        $header = $this->tableHeaderLine($columns, $widths);

        $rows = $this->filteredRows();

        if ($rows === []) {
            $filter = $this->effectiveFilter();
            $message = $filter !== ''
                ? 'No resources match filter "'.$filter.'".'
                : 'No resources found.';

            return [$header, '  '.Theme::muted($message)];
        }

        $count = count($rows);
        $selected = (int) ($this->selection[$key] ?? 0);
        $selected = min(max(0, $selected), $count - 1);
        $this->selection[$key] = $selected;

        if ($availableRows === 0) {
            return [$header];
        }

        $offset = (int) ($this->scroll[$key] ?? 0);

        if ($selected < $offset) {
            $offset = $selected;
        }

        if ($selected >= $offset + $availableRows) {
            $offset = $selected - $availableRows + 1;
        }

        $offset = min(max(0, $offset), max(0, $count - $availableRows));
        $this->scroll[$key] = $offset;

        $body = [$header];

        foreach (array_slice($rows, $offset, $availableRows) as $index => $row) {
            $isSelected = ($offset + $index) === $selected;
            $body[] = $this->formatRow(
                $this->rowCells($page, $row),
                $this->rowColors($page, $row),
                $widths,
                $width,
                $isSelected,
            );
        }

        return $body;
    }

    /**
     * @return list<string>
     */
    private function errorBody(string $error, int $width): array
    {
        $lines = [Theme::error(' Error loading data'), ''];

        foreach (Format::wrap($error, max(20, $width - 2)) as $line) {
            $lines[] = ' '.$line;
        }

        $lines[] = '';
        $lines[] = ' '.Theme::muted('Press r to retry.');

        return $lines;
    }

    /**
     * @param  list<array{label: string, width: int|null}>  $columns
     * @return array<int, int>
     */
    private function resolveWidths(array $columns, int $width): array
    {
        $fixed = 0;

        foreach ($columns as $column) {
            if ($column['width'] !== null) {
                $fixed += $column['width'];
            }
        }

        $widths = [];

        foreach ($columns as $column) {
            $widths[] = $column['width'] !== null ? $column['width'] : max(8, $width - $fixed);
        }

        return $widths;
    }

    /**
     * @param  list<array{label: string, width: int|null}>  $columns
     * @param  array<int, int>  $widths
     */
    private function tableHeaderLine(array $columns, array $widths): string
    {
        $plain = '';

        foreach ($columns as $index => $column) {
            $columnWidth = max(1, $widths[$index] ?? 1);
            $plain .= ' '.Format::pad($column['label'], $columnWidth - 1);
        }

        return Theme::tableHeader($plain);
    }

    /**
     * @param  list<array{label: string, width: int|null}>  $columns
     * @param  list<array<string, mixed>>  $rows
     * @param  callable(array<string, mixed>): list<string>  $cells
     * @param  callable(array<string, mixed>): array<int, int>  $colors
     * @return list<string>
     */
    private function tableLines(array $columns, array $rows, callable $cells, callable $colors, int $width): array
    {
        $widths = $this->resolveWidths($columns, $width);
        $lines = [$this->tableHeaderLine($columns, $widths)];

        foreach ($rows as $row) {
            $lines[] = $this->formatRow($cells($row), $colors($row), $widths, $width, false);
        }

        return $lines;
    }

    /**
     * @param  list<string>  $cells
     * @param  array<int, int>  $colors
     * @param  array<int, int>  $widths
     */
    private function formatRow(array $cells, array $colors, array $widths, int $width, bool $selected): string
    {
        $parts = [];

        foreach ($cells as $index => $cell) {
            $columnWidth = max(1, $widths[$index] ?? 1);
            $parts[] = ' '.Format::pad((string) $cell, $columnWidth - 1);
        }

        $plainLine = rtrim(implode('', $parts));

        if ($selected) {
            return Theme::selectedRow($plainLine, $width);
        }

        $styled = '';

        foreach ($parts as $index => $part) {
            $color = $colors[$index] ?? null;
            $styled .= $color !== null ? Ansi::style($part, foreground: $color) : $part;
        }

        return $styled;
    }

    /**
     * @return list<array{label: string, width: int|null}>
     */
    private function columnsFor(string $page): array
    {
        return match ($page) {
            'queues' => [
                ['label' => 'QUEUE', 'width' => null],
                ['label' => 'PROCESSES', 'width' => 11],
                ['label' => 'LENGTH', 'width' => 9],
                ['label' => 'WAIT', 'width' => 10],
            ],
            'supervisors' => [
                ['label' => 'SUPERVISOR', 'width' => 24],
                ['label' => 'STATUS', 'width' => 10],
                ['label' => 'PID', 'width' => 8],
                ['label' => 'WORKERS', 'width' => 9],
                ['label' => 'BALANCE', 'width' => 10],
                ['label' => 'QUEUE', 'width' => null],
            ],
            'jobs' => [
                ['label' => 'ID', 'width' => 10],
                ['label' => 'QUEUE', 'width' => 18],
                ['label' => 'JOB', 'width' => null],
                ['label' => 'STATUS', 'width' => 11],
                ['label' => 'DURATION', 'width' => 10],
                ['label' => 'AGE', 'width' => 8],
            ],
            'failed' => [
                ['label' => 'ID', 'width' => 10],
                ['label' => 'QUEUE', 'width' => 18],
                ['label' => 'JOB', 'width' => 26],
                ['label' => 'AGE', 'width' => 8],
                ['label' => 'EXCEPTION', 'width' => null],
            ],
            'batches' => [
                ['label' => 'ID', 'width' => 10],
                ['label' => 'NAME', 'width' => null],
                ['label' => 'PROGRESS', 'width' => 15],
                ['label' => 'FAILED', 'width' => 8],
                ['label' => 'CREATED', 'width' => 9],
                ['label' => 'FINISHED', 'width' => 9],
            ],
            'metrics' => [
                ['label' => 'NAME', 'width' => null],
                ['label' => 'THROUGHPUT', 'width' => 12],
                ['label' => 'RUNTIME', 'width' => 12],
            ],
            'tags' => [
                ['label' => 'TAG', 'width' => null],
                ['label' => 'JOBS', 'width' => 8],
            ],
            default => [],
        };
    }

    /**
     * @param  array<string, mixed>  $row
     * @return list<string>
     */
    private function rowCells(string $page, array $row): array
    {
        return match ($page) {
            'queues' => [
                Value::string($row['name'] ?? ''),
                Value::string($row['processes'] ?? 0),
                Value::string($row['length'] ?? 0),
                Format::duration(Value::float($row['wait'] ?? 0)),
            ],
            'supervisors' => [
                self::shortSupervisorName(Value::string($row['name'] ?? '')),
                Value::string($row['status'] ?? ''),
                Value::dash($row['pid'] ?? null),
                (string) Value::sumInts($row['processes'] ?? []),
                $this->optionString(Value::assoc($row['options'] ?? null), 'balance') ?: '-',
                $this->optionString(Value::assoc($row['options'] ?? null), 'queue') ?: '-',
            ],
            'jobs' => [
                Value::string($row['id'] ?? ''),
                Value::string($row['queue'] ?? ''),
                Format::shortClass(Value::string($row['name'] ?? '')),
                Value::string($row['status'] ?? ''),
                Format::duration(isset($row['runtime']) ? Value::float($row['runtime']) : null),
                Format::age($this->jobAgeTimestamp($row), $this->now()),
            ],
            'failed' => [
                Value::string($row['id'] ?? ''),
                Value::string($row['queue'] ?? ''),
                Format::shortClass(Value::string($row['name'] ?? '')),
                Format::age($this->jobAgeTimestamp($row), $this->now()),
                $this->firstExceptionLine(Value::string($row['exception'] ?? '')),
            ],
            'batches' => [
                Format::shortId(Value::string($row['id'] ?? '')),
                Value::string($row['name'] ?? '') !== '' ? Value::string($row['name'] ?? '') : '(unnamed)',
                Value::string($row['processed_jobs'] ?? 0).'/'.Value::string($row['total_jobs'] ?? 0).' ('.Value::string($row['progress'] ?? 0).'%)',
                Value::string($row['failed_jobs'] ?? 0),
                Format::age(isset($row['created_at']) ? Value::float($row['created_at']) : null, $this->now()),
                $this->batchFinishedLabel($row),
            ],
            'metrics' => [
                $this->metricsType === 'jobs'
                    ? Format::shortClass(Value::string($row['name'] ?? ''))
                    : Value::string($row['name'] ?? ''),
                Value::string($row['throughput'] ?? 0),
                Format::milliseconds(isset($row['runtime_ms']) ? Value::float($row['runtime_ms']) : null),
            ],
            'tags' => [
                Value::string($row['tag'] ?? ''),
                Value::string($row['count'] ?? 0),
            ],
            default => [],
        };
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<int, int>
     */
    private function rowColors(string $page, array $row): array
    {
        return match ($page) {
            'supervisors' => [1 => Theme::statusColor(Value::string($row['status'] ?? ''))],
            'jobs' => [3 => Theme::statusColor(Value::string($row['status'] ?? ''))],
            'batches' => [3 => Value::int($row['failed_jobs'] ?? 0) > 0 ? 203 : 42],
            default => [],
        };
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function jobAgeTimestamp(array $row): ?float
    {
        $status = Value::string($row['status'] ?? '');
        $failedAt = isset($row['failed_at']) ? Value::float($row['failed_at']) : null;
        $completedAt = isset($row['completed_at']) ? Value::float($row['completed_at']) : null;
        $reservedAt = isset($row['reserved_at']) ? Value::float($row['reserved_at']) : null;
        $pushedAt = isset($row['pushed_at']) ? Value::float($row['pushed_at']) : null;

        return match ($status) {
            'failed' => $failedAt ?? $reservedAt ?? $pushedAt,
            'pending' => $pushedAt ?? $reservedAt,
            'completed' => $completedAt ?? $reservedAt ?? $pushedAt,
            default => $completedAt ?? $failedAt ?? $reservedAt ?? $pushedAt,
        };
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function batchFinishedLabel(array $row): string
    {
        if (isset($row['finished_at'])) {
            return Format::age(Value::float($row['finished_at']), $this->now());
        }

        if (isset($row['cancelled_at'])) {
            return 'cancelled';
        }

        return 'pending';
    }

    /**
     * @param  array<string, mixed>  $options
     */
    private function optionString(array $options, string $key): string
    {
        $value = $options[$key] ?? '';

        if (is_array($value)) {
            return implode(',', array_map(fn ($item) => is_scalar($item) ? (string) $item : '', $value));
        }

        return is_scalar($value) ? (string) $value : '';
    }

    private function firstExceptionLine(string $exception): string
    {
        $line = strtok($exception, "\r\n");

        return $line === false ? '' : trim($line);
    }

    /**
     * @param  array<string, mixed>  $detail
     * @return list<string>
     */
    private function detailLines(array $detail, int $width): array
    {
        $kind = Value::string($detail['kind'] ?? '');
        $row = Value::assoc($detail['row'] ?? null);
        $extra = Value::assoc($detail['extra'] ?? null);
        $source = Value::string($detail['source'] ?? '');

        return match ($kind) {
            'queue' => $this->queueDetailLines($row, $width),
            'supervisor' => $this->supervisorDetailLines($row, $width),
            'job' => $this->jobDetailLines($row, $width),
            'batch' => $this->batchDetailLines($row, $width),
            'metric' => $this->metricDetailLines($row, $extra, $source, $width),
            'tag' => $this->tagDetailLines($row, $extra, $width),
            default => [],
        };
    }

    private function detailField(string $label, string $value): string
    {
        return ' '.Ansi::style(Format::pad($label, 16), foreground: 244).' '.$value;
    }

    /**
     * @return list<string>
     */
    private function indentedWrapped(string $text, int $width): array
    {
        return array_map(
            fn (string $line) => ' '.$line,
            Format::wrap($text, max(20, $width - 2)),
        );
    }

    /**
     * @param  array<string, mixed>  $row
     * @return list<string>
     */
    private function queueDetailLines(array $row, int $width): array
    {
        $lines = [
            $this->detailField('Queue', Value::string($row['name'] ?? '')),
            $this->detailField('Processes', Value::string($row['processes'] ?? 0)),
            $this->detailField('Length', Value::string($row['length'] ?? 0)),
            $this->detailField('Wait', Format::duration(Value::float($row['wait'] ?? 0))),
        ];

        $split = Value::rows($row['split_queues'] ?? null);

        if ($split !== []) {
            $lines[] = '';
            $lines[] = Theme::section('SPLIT QUEUES');
            $columns = [
                ['label' => 'QUEUE', 'width' => null],
                ['label' => 'LENGTH', 'width' => 9],
                ['label' => 'WAIT', 'width' => 10],
            ];

            $lines = array_merge($lines, $this->tableLines(
                $columns,
                $split,
                fn (array $splitQueue) => [
                    Value::string($splitQueue['name'] ?? ''),
                    Value::string($splitQueue['length'] ?? 0),
                    Format::duration(Value::float($splitQueue['wait'] ?? 0)),
                ],
                fn () => [],
                $width,
            ));
        }

        return $lines;
    }

    /**
     * @param  array<string, mixed>  $row
     * @return list<string>
     */
    private function supervisorDetailLines(array $row, int $width): array
    {
        $status = Value::string($row['status'] ?? '');

        $lines = [
            $this->detailField('Name', Value::string($row['name'] ?? '')),
            $this->detailField('Master', Value::string($row['master_name'] ?? ($row['master'] ?? '')).' ('.Value::string($row['master_status'] ?? '').')'),
            $this->detailField('Environment', Value::string($row['environment'] ?? '')),
            $this->detailField('Status', Ansi::style($status, foreground: Theme::statusColor($status))),
            $this->detailField('PID', Value::dash($row['pid'] ?? null)),
            $this->detailField('Master PID', Value::dash($row['master_pid'] ?? null)),
        ];

        $processes = Value::assoc($row['processes'] ?? null);

        if ($processes !== []) {
            $lines[] = '';
            $lines[] = Theme::section('WORKERS');

            foreach ($processes as $queue => $count) {
                $lines[] = $this->detailField(Value::string($queue), Value::string($count));
            }
        }

        $options = Value::assoc($row['options'] ?? null);
        $lines[] = '';
        $lines[] = Theme::section('OPTIONS');
        $lines = array_merge($lines, $this->indentedWrapped(Format::json($options), $width));

        return $lines;
    }

    /**
     * @param  array<string, mixed>  $row
     * @return list<string>
     */
    private function jobDetailLines(array $row, int $width): array
    {
        $status = Value::string($row['status'] ?? '');
        $connection = Value::string($row['connection'] ?? '');
        $queue = Value::string($row['queue'] ?? '').($connection !== '' ? ' ('.$connection.')' : '');
        $attempts = isset($row['attempts']) ? Value::string($row['attempts']) : '-';

        if (isset($row['max_tries'])) {
            $attempts .= ' / '.Value::string($row['max_tries']);
        }

        $lines = [
            $this->detailField('ID', Value::string($row['id'] ?? '')),
            $this->detailField('Job', Value::string($row['name'] ?? '')),
            $this->detailField('Queue', $queue),
            $this->detailField('Status', Ansi::style($status, foreground: Theme::statusColor($status))),
            $this->detailField('Duration', Format::duration(isset($row['runtime']) ? Value::float($row['runtime']) : null)),
            $this->detailField('Attempts', $attempts),
            $this->detailField('Pushed at', Format::date(isset($row['pushed_at']) ? Value::float($row['pushed_at']) : null)),
            $this->detailField('Reserved at', Format::date(isset($row['reserved_at']) ? Value::float($row['reserved_at']) : null)),
        ];

        if (isset($row['completed_at'])) {
            $lines[] = $this->detailField('Completed at', Format::date(Value::float($row['completed_at'])));
        }

        if (isset($row['failed_at'])) {
            $lines[] = $this->detailField('Failed at', Format::date(Value::float($row['failed_at'])));
        }

        $retriedBy = $row['retried_by'] ?? null;

        if ($retriedBy !== null && $retriedBy !== '' && $retriedBy !== []) {
            $lines[] = $this->detailField('Retried by', is_scalar($retriedBy) ? (string) $retriedBy : Format::json($retriedBy));
        }

        $lines[] = '';
        $lines[] = Theme::section('PAYLOAD');
        $lines = array_merge($lines, $this->indentedWrapped(Format::json($row['payload'] ?? []), $width));

        $exception = $row['exception'] ?? null;

        if (is_string($exception) && $exception !== '') {
            $lines[] = '';
            $lines[] = Theme::section('EXCEPTION');

            foreach (Format::wrap($exception, max(20, $width - 2)) as $line) {
                $lines[] = $line === '' ? '' : ' '.Ansi::style($line, foreground: 203);
            }
        }

        $context = $row['context'] ?? null;

        if (is_string($context) && $context !== '') {
            $decoded = json_decode($context, true);
            $lines[] = '';
            $lines[] = Theme::section('CONTEXT');
            $lines = array_merge($lines, $this->indentedWrapped(Format::json($decoded ?? $context), $width));
        }

        return $lines;
    }

    /**
     * @param  array<string, mixed>  $row
     * @return list<string>
     */
    private function batchDetailLines(array $row, int $width): array
    {
        $name = Value::string($row['name'] ?? '');

        $lines = [
            $this->detailField('ID', Value::string($row['id'] ?? '')),
            $this->detailField('Name', $name !== '' ? $name : '(unnamed)'),
            $this->detailField('Progress', Value::string($row['processed_jobs'] ?? 0).' / '.Value::string($row['total_jobs'] ?? 0).' ('.Value::string($row['progress'] ?? 0).'%)'),
            $this->detailField('Pending jobs', Value::string($row['pending_jobs'] ?? 0)),
            $this->detailField('Failed jobs', Value::string($row['failed_jobs'] ?? 0)),
            $this->detailField('Created at', Format::date(isset($row['created_at']) ? Value::float($row['created_at']) : null)),
            $this->detailField('Finished at', Format::date(isset($row['finished_at']) ? Value::float($row['finished_at']) : null)),
            $this->detailField('Cancelled at', Format::date(isset($row['cancelled_at']) ? Value::float($row['cancelled_at']) : null)),
        ];

        $failedIds = Value::assoc($row['failed_job_ids'] ?? null);

        if ($failedIds !== []) {
            $lines[] = '';
            $lines[] = Theme::section('FAILED JOB IDS');

            foreach ($failedIds as $failedId) {
                $lines[] = ' '.Value::string($failedId);
            }
        }

        $options = Value::assoc($row['options'] ?? null);

        if ($options !== []) {
            $lines[] = '';
            $lines[] = Theme::section('OPTIONS');
            $lines = array_merge($lines, $this->indentedWrapped(Format::json($options), $width));
        }

        return $lines;
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  array<string, mixed>  $extra
     * @return list<string>
     */
    private function metricDetailLines(array $row, array $extra, string $source, int $width): array
    {
        $lines = [
            $this->detailField('Name', Value::string($row['name'] ?? '')),
            $this->detailField('Kind', $source === 'queues' ? 'Queue' : 'Job'),
            $this->detailField('Throughput', Value::string($row['throughput'] ?? 0)),
            $this->detailField('Avg runtime', Format::milliseconds(isset($row['runtime_ms']) ? Value::float($row['runtime_ms']) : null)),
        ];

        $snapshots = Value::rows($extra['snapshots'] ?? null);
        $lines[] = '';
        $lines[] = Theme::section('SNAPSHOTS ('.count($snapshots).')');

        if ($snapshots === []) {
            $lines[] = '  '.Theme::muted('No snapshots recorded.');

            return $lines;
        }

        $snapshots = array_reverse($snapshots);
        $columns = [
            ['label' => 'TIME', 'width' => 10],
            ['label' => 'THROUGHPUT', 'width' => 12],
            ['label' => 'RUNTIME', 'width' => 12],
        ];

        if ($source === 'queues') {
            $columns[] = ['label' => 'WAIT', 'width' => 10];
        }

        $lines = array_merge($lines, $this->tableLines(
            $columns,
            $snapshots,
            function (array $snapshot) use ($source) {
                $cells = [
                    Format::time(isset($snapshot['time']) ? Value::float($snapshot['time']) : null),
                    Value::string($snapshot['throughput'] ?? 0),
                    Format::milliseconds(isset($snapshot['runtime_ms']) ? Value::float($snapshot['runtime_ms']) : null),
                ];

                if ($source === 'queues') {
                    $cells[] = Format::duration(isset($snapshot['wait']) ? Value::float($snapshot['wait']) : null);
                }

                return $cells;
            },
            fn () => [],
            $width,
        ));

        return $lines;
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  array<string, mixed>  $extra
     * @return list<string>
     */
    private function tagDetailLines(array $row, array $extra, int $width): array
    {
        $recent = Value::int($extra['recent'] ?? 0);
        $failed = Value::int($extra['failed'] ?? 0);

        $lines = [
            $this->detailField('Tag', Value::string($row['tag'] ?? '')),
            $this->detailField('Recent jobs', (string) $recent),
            $this->detailField('Failed jobs', (string) $failed),
            $this->detailField('Total', (string) ($recent + $failed)),
        ];

        $jobs = Value::rows($extra['jobs'] ?? null);
        $lines[] = '';
        $lines[] = Theme::section('RECENT JOBS ('.count($jobs).')');

        if ($jobs === []) {
            $lines[] = '  '.Theme::muted('No recent jobs.');

            return $lines;
        }

        $columns = [
            ['label' => 'ID', 'width' => 10],
            ['label' => 'QUEUE', 'width' => 18],
            ['label' => 'JOB', 'width' => null],
            ['label' => 'STATUS', 'width' => 11],
            ['label' => 'AGE', 'width' => 8],
        ];

        $lines = array_merge($lines, $this->tableLines(
            $columns,
            $jobs,
            fn (array $job) => [
                Value::string($job['id'] ?? ''),
                Value::string($job['queue'] ?? ''),
                Format::shortClass(Value::string($job['name'] ?? '')),
                Value::string($job['status'] ?? ''),
                Format::age($this->jobAgeTimestamp($job), $this->now()),
            ],
            fn (array $job) => [3 => Theme::statusColor(Value::string($job['status'] ?? ''))],
            $width,
        ));

        return $lines;
    }

    /**
     * @return list<string>
     */
    private function helpLines(int $width): array
    {
        $keyWidth = min(24, max(12, $width - 20));
        $lines = [Theme::section('KEYBOARD SHORTCUTS')];

        $shortcuts = [
            ['j/k, Up/Down', 'Move selection or scroll'],
            ['g / G', 'Jump to top / bottom'],
            ['PgUp/PgDn, Ctrl+U/D', 'Page up / down'],
            ['Enter', 'Open details, apply filter, or run command'],
            ['Esc', 'Back, clear filter, or cancel'],
            ['/', 'Filter current list'],
            ['1-8, Tab, Shift+Tab', 'Switch pages'],
            ['Left/Right', 'Switch job/metric type or page'],
            ['r', 'Refresh now'],
            [':', 'Command prompt'],
            ['?', 'Toggle this help'],
            ['q, Ctrl+C', 'Quit'],
        ];

        foreach ($shortcuts as [$key, $description]) {
            $lines[] = ' '.Ansi::style(Format::pad($key, $keyWidth), foreground: 39, bold: true).' '.$description;
        }

        $lines[] = '';
        $lines[] = Theme::section('PAGE ACTIONS');

        $actions = [
            ['R', 'Retry selected failed job (Failed page or failed job detail)'],
            ['d', 'Forget selected failed job (Failed page or failed job detail)'],
            ['p', 'Pause or resume selected supervisor (Supervisors page or detail)'],
            ['y / n', 'Confirm or cancel a pending action (Esc also cancels)'],
            ['Ctrl+U', 'Clear filter or command input'],
        ];

        foreach ($actions as [$key, $description]) {
            $lines[] = ' '.Ansi::style(Format::pad($key, $keyWidth), foreground: 39, bold: true).' '.$description;
        }

        $lines[] = '';
        $lines[] = Theme::section('COMMANDS (:)');

        $commands = [
            ['overview', 'Show dashboard overview'],
            ['queues', 'Show queue workload'],
            ['supervisors', 'Show masters and supervisors (alias: masters)'],
            ['jobs [pending|recent|completed|silenced]', 'Show jobs of a type'],
            ['failed', 'Show failed jobs'],
            ['batches', 'Show job batches'],
            ['metrics [jobs|queues]', 'Show metrics'],
            ['tags', 'Show monitored tags (alias: monitoring)'],
            ['refresh', 'Reload current page'],
            ['quit', 'Exit Horizon CLI'],
        ];

        $commandWidth = min(42, max(20, $width - 20));

        foreach ($commands as [$command, $description]) {
            $lines[] = ' '.Ansi::style(Format::pad($command, $commandWidth), foreground: 39).' '.$description;
        }

        $lines[] = '';
        $lines[] = ' '.Theme::muted('Auto-refreshing every '.$this->refreshInterval.'s. Press q to quit.');

        return $lines;
    }

    private function periodLabel(int $minutes): string
    {
        if ($minutes <= 0) {
            return 'recent';
        }

        if ($minutes % 1440 === 0) {
            return intdiv($minutes, 1440).'d';
        }

        if ($minutes % 60 === 0) {
            return intdiv($minutes, 60).'h';
        }

        return $minutes.'m';
    }

    /**
     * @param  array<string, mixed>  $stats
     */
    private function formatWait(array $stats): string
    {
        $queue = $stats['wait_queue'] ?? null;
        $seconds = $stats['wait_seconds'] ?? null;

        if ($queue === null || $seconds === null) {
            return '-';
        }

        return Value::string($queue).': '.Format::duration(Value::float($seconds));
    }

    private static function shortSupervisorName(string $name): string
    {
        $position = strrpos($name, ':');

        return $position === false ? $name : substr($name, $position + 1);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function filteredRows(?string $page = null): array
    {
        $page ??= $this->page;
        $key = $this->stateKey($page);

        if (($this->errors[$key] ?? null) !== null) {
            return [];
        }

        if (! array_key_exists($key, $this->cache)) {
            return [];
        }

        $data = $this->cache[$key];

        $rows = match ($page) {
            'queues', 'supervisors', 'tags' => Value::rows($data),
            'jobs', 'failed' => is_array($data) ? Value::rows($data['jobs'] ?? null) : [],
            'batches' => is_array($data) ? Value::rows($data['batches'] ?? null) : [],
            'metrics' => is_array($data) ? Value::rows($data['rows'] ?? null) : [],
            default => [],
        };

        $filter = $this->filterFor($key);

        if ($filter === '') {
            return $rows;
        }

        $filtered = [];

        foreach ($rows as $row) {
            if (mb_stripos($this->searchText($page, $row), $filter) !== false) {
                $filtered[] = $row;
            }
        }

        return $filtered;
    }

    private function filterFor(string $key): string
    {
        if ($this->inputMode === 'filter' && $key === $this->stateKey()) {
            return trim($this->input);
        }

        return trim($this->filters[$key] ?? '');
    }

    private function effectiveFilter(): string
    {
        return $this->filterFor($this->stateKey());
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function searchText(string $page, array $row): string
    {
        $parts = match ($page) {
            'queues' => array_merge(
                [Value::string($row['name'] ?? '')],
                array_map(
                    fn (array $split): string => Value::string($split['name'] ?? ''),
                    Value::rows($row['split_queues'] ?? null),
                ),
            ),
            'supervisors' => [
                Value::string($row['name'] ?? ''),
                Value::string($row['master'] ?? ''),
                Value::string($row['status'] ?? ''),
                $this->optionString(Value::assoc($row['options'] ?? null), 'queue'),
                $this->optionString(Value::assoc($row['options'] ?? null), 'balance'),
            ],
            'jobs', 'failed' => [
                Value::string($row['id'] ?? ''),
                Value::string($row['queue'] ?? ''),
                Value::string($row['name'] ?? ''),
                Format::shortClass(Value::string($row['name'] ?? '')),
                Value::string($row['status'] ?? ''),
                $this->firstExceptionLine(Value::string($row['exception'] ?? '')),
            ],
            'batches' => [
                Value::string($row['id'] ?? ''),
                Value::string($row['name'] ?? ''),
            ],
            'metrics' => [Value::string($row['name'] ?? '')],
            'tags' => [Value::string($row['tag'] ?? '')],
            default => [],
        };

        return implode(' ', $parts);
    }

    private function stateKey(?string $page = null): string
    {
        $page ??= $this->page;

        return match ($page) {
            'jobs' => 'jobs:'.$this->jobsType,
            'metrics' => 'metrics:'.$this->metricsType,
            default => $page,
        };
    }

    private function clampSelection(): void
    {
        if ($this->page === 'overview') {
            return;
        }

        $key = $this->stateKey();
        $rows = $this->filteredRows();
        $count = count($rows);
        $selected = (int) ($this->selection[$key] ?? 0);
        $this->selection[$key] = $count === 0 ? 0 : min(max(0, $selected), $count - 1);
        $this->scroll[$key] = max(0, (int) ($this->scroll[$key] ?? 0));
    }

    private function now(): float
    {
        return ($this->clock)();
    }
}
