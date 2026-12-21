<?php

declare(strict_types=1);

namespace CyanRock\LaravelHorizonCli\Tui;

use Closure;
use CyanRock\LaravelHorizonCli\Data\HorizonActions;
use CyanRock\LaravelHorizonCli\Data\HorizonData;
use CyanRock\LaravelHorizonCli\Support\Format;
use CyanRock\LaravelHorizonCli\Support\Value;
use Throwable;

final class Application
{
    public const PAGES = ['dashboard', 'monitoring', 'metrics', 'batches', 'pending', 'completed', 'silenced', 'failed'];

    public const PAGE_TITLES = [
        'dashboard' => 'Dashboard',
        'monitoring' => 'Monitoring',
        'metrics' => 'Metrics',
        'batches' => 'Batches',
        'pending' => 'Pending Jobs',
        'completed' => 'Completed Jobs',
        'silenced' => 'Silenced Jobs',
        'failed' => 'Failed Jobs',
    ];

    public const METRIC_KINDS = ['jobs', 'queues'];

    private const PAGE_SIZE = 50;

    private string $page = 'dashboard';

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
     * @var array<string, int>
     */
    private array $jobOffsets = [];

    /**
     * @var array<string, list<string>>
     */
    private array $batchCursors = [];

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

    private int $dashboardMaxScroll = 0;

    private int $detailMaxScroll = 0;

    private int $helpMaxScroll = 0;

    private ?float $lastRefreshedAt = null;

    /**
     * @var Closure(): float
     */
    private Closure $clock;

    private ?int $detailRowLineStart = null;

    public function __construct(
        private HorizonData $data,
        private HorizonActions $actions,
        private int $refreshInterval = 5,
        ?callable $clock = null,
    ) {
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
                'dashboard' => $this->data->dashboard(),
                'monitoring' => $this->data->tags(),
                'metrics' => $this->data->metrics($this->metricsType),
                'batches' => $this->data->batches($this->storedFilter('batches') ?: null, $this->currentBatchBeforeId()),
                'pending' => $this->data->jobs('pending', $this->jobOffset()),
                'completed' => $this->data->jobs('completed', $this->jobOffset()),
                'silenced' => $this->data->jobs('silenced', $this->jobOffset()),
                'failed' => $this->data->failedJobs($this->storedFilter('failed'), $this->jobOffset()),
                default => null,
            };

            $this->cache[$key] = $data;
            $this->errors[$key] = null;
        } catch (Throwable $exception) {
            $this->errors[$key] = $exception->getMessage();
        }

        $this->lastRefreshedAt = $this->now();
        $this->clampSelection();

        if ($this->detail !== null) {
            $this->reloadDetail();
        }
    }

    public function refreshInterval(): int
    {
        return max(1, $this->refreshInterval);
    }

    public function shouldQuit(): bool
    {
        return $this->quit;
    }

    /**
     * @return list<string>
     */
    public function render(int $width, int $height): array
    {
        $width = max(20, $width);

        if ($this->showHelp) {
            return $this->renderHelp($width, $height);
        }

        if ($this->detail !== null) {
            return $this->renderDetail($width, $height);
        }

        return $this->renderMain($width, $height);
    }

    public function handleKey(Key $key): void
    {
        if ($key->name === 'ctrl+c') {
            $this->quit = true;

            return;
        }

        if ($this->showHelp) {
            $this->handleHelpKey($key);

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

        if ($this->detail !== null) {
            $this->handleDetailKey($key);

            return;
        }

        $this->handleListKey($key);
    }

    private function now(): float
    {
        return ($this->clock)();
    }

    private function stateKey(): string
    {
        if ($this->page === 'metrics') {
            return 'metrics:'.$this->metricsType;
        }

        return $this->page;
    }

    private function navigateTo(string $page): void
    {
        if (! in_array($page, self::PAGES, true)) {
            return;
        }

        $this->page = $page;
        $this->detail = null;
        $this->refresh();
    }

    private function cyclePage(int $delta): void
    {
        $index = array_search($this->page, self::PAGES, true);
        $current = is_int($index) ? $index : 0;
        $count = count(self::PAGES);
        $next = (($current + $delta) % $count + $count) % $count;
        $this->navigateTo(self::PAGES[$next]);
    }

    private function cycleMetricKind(): void
    {
        $this->metricsType = $this->metricsType === 'jobs' ? 'queues' : 'jobs';
        $this->detail = null;
        $this->refresh();
    }

    private function isServerSearchPage(): bool
    {
        return in_array($this->page, ['batches', 'failed'], true);
    }

    private function storedFilter(string $key): string
    {
        return trim($this->filters[$key] ?? '');
    }

    private function filterFor(string $key): string
    {
        if ($this->inputMode === 'filter' && $key === $this->stateKey() && ! $this->isServerSearchPage()) {
            return trim($this->input);
        }

        return $this->storedFilter($key);
    }

    private function effectiveFilter(): string
    {
        return $this->filterFor($this->stateKey());
    }

    private function resetPagination(string $key): void
    {
        if ($this->page === 'batches') {
            $this->batchCursors[$key] = [''];
        } else {
            $this->jobOffsets[$key] = -1;
        }
    }

    private function jobOffset(): int
    {
        return Value::int($this->jobOffsets[$this->stateKey()] ?? -1, -1);
    }

    private function changeJobPage(int $delta): void
    {
        if (! in_array($this->page, ['pending', 'completed', 'silenced', 'failed'], true)) {
            return;
        }

        $key = $this->stateKey();
        $data = $this->cache[$key] ?? null;
        $total = is_array($data) ? Value::int($data['total'] ?? 0) : 0;
        $offset = $this->jobOffset();

        if ($delta > 0) {
            if ($offset + 51 >= $total) {
                return;
            }

            $this->jobOffsets[$key] = $offset + self::PAGE_SIZE;
        } else {
            if ($offset < 0) {
                return;
            }

            $this->jobOffsets[$key] = max(-1, $offset - self::PAGE_SIZE);
        }

        $this->selection[$key] = 0;
        $this->scroll[$key] = 0;
        $this->refresh();
    }

    /**
     * @return list<string>
     */
    private function batchCursorStack(): array
    {
        return $this->batchCursors[$this->stateKey()] ?? [''];
    }

    private function currentBatchBeforeId(): ?string
    {
        $stack = $this->batchCursorStack();
        $before = $stack[count($stack) - 1] ?? '';

        return $before !== '' ? $before : null;
    }

    private function batchPage(): int
    {
        return max(1, count($this->batchCursorStack()));
    }

    private function changeBatchPage(int $delta): void
    {
        if ($this->page !== 'batches') {
            return;
        }

        $key = $this->stateKey();
        $stack = $this->batchCursorStack();

        if ($delta > 0) {
            $rows = $this->filteredRows();

            if (count($rows) < self::PAGE_SIZE) {
                return;
            }

            $last = $rows[count($rows) - 1];
            $id = Value::string($last['id'] ?? '');

            if ($id === '') {
                return;
            }

            $stack[] = $id;
        } else {
            if (count($stack) <= 1) {
                return;
            }

            array_pop($stack);
        }

        $this->batchCursors[$key] = $stack;
        $this->selection[$key] = 0;
        $this->scroll[$key] = 0;
        $this->refresh();
    }

    private function applyFilter(string $value): void
    {
        $key = $this->stateKey();
        $this->filters[$key] = $value;
        $this->selection[$key] = 0;
        $this->scroll[$key] = 0;

        if ($this->isServerSearchPage()) {
            $this->resetPagination($key);
            $this->refresh();

            return;
        }

        $this->clampSelection();
    }

    private function clearFilter(): void
    {
        $key = $this->stateKey();

        if ($this->storedFilter($key) === '') {
            return;
        }

        $this->filters[$key] = '';
        $this->selection[$key] = 0;
        $this->scroll[$key] = 0;

        if ($this->isServerSearchPage()) {
            $this->resetPagination($key);
            $this->refresh();

            return;
        }

        $this->clampSelection();
    }

    private function onFilterInputChanged(): void
    {
        if ($this->isServerSearchPage()) {
            return;
        }

        $key = $this->stateKey();
        $this->selection[$key] = 0;
        $this->scroll[$key] = 0;
        $this->clampSelection();
    }

    private function applyMonitorTag(string $tag): void
    {
        if ($tag === '') {
            $this->flashMessage('warning', 'Tag is required.');

            return;
        }

        try {
            $this->actions->monitorTag($tag);
            $this->flashMessage('success', 'Monitoring tag '.$tag.'.');
            $this->refresh();
        } catch (Throwable $exception) {
            $this->flashMessage('error', $exception->getMessage());
        }
    }

    private function flashMessage(string $type, string $message): void
    {
        $this->flash = ['type' => $type, 'message' => $message, 'at' => $this->now()];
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

    private function startInput(string $mode): void
    {
        $this->inputMode = $mode;
        $this->input = $mode === 'filter' ? $this->storedFilter($this->stateKey()) : '';
    }

    private function handleInputKey(Key $key): void
    {
        $mode = $this->inputMode;

        if ($key->name === 'esc') {
            $wasFilter = $mode === 'filter';
            $this->inputMode = null;
            $this->input = '';

            if ($wasFilter) {
                $this->onFilterInputChanged();
            }

            return;
        }

        if ($key->name === 'enter') {
            $value = trim($this->input);
            $this->inputMode = null;
            $this->input = '';

            if ($mode === 'filter') {
                $this->applyFilter($value);
            } elseif ($mode === 'command') {
                $this->executeCommand($value);
            } elseif ($mode === 'tag') {
                $this->applyMonitorTag($value);
            }

            return;
        }

        if ($key->name === 'ctrl+u') {
            $this->input = '';

            if ($mode === 'filter') {
                $this->onFilterInputChanged();
            }

            return;
        }

        if ($key->name === 'backspace') {
            if ($this->input !== '') {
                $this->input = mb_substr($this->input, 0, -1, 'UTF-8');

                if ($mode === 'filter') {
                    $this->onFilterInputChanged();
                }
            }

            return;
        }

        if ($key->name === 'char' && $key->text !== '') {
            $this->input .= $key->text;

            if ($mode === 'filter') {
                $this->onFilterInputChanged();
            }
        }
    }

    private function handleConfirmKey(Key $key): void
    {
        if ($key->name === 'esc' || $key->is('n')) {
            $this->confirm = null;

            return;
        }

        if ($key->is('y')) {
            $this->executeConfirm();
        }
    }

    private function executeConfirm(): void
    {
        $confirm = $this->confirm;

        if ($confirm === null) {
            return;
        }

        $this->confirm = null;
        $type = Value::string($confirm['type'] ?? '');
        $closeDetail = (bool) ($confirm['close_detail'] ?? false);

        try {
            if ($type === 'retry_failed') {
                $id = Value::string($confirm['id'] ?? '');
                $this->actions->retryFailedJob($id);
                $this->flashMessage('success', 'Retried failed job #'.Format::shortId($id).'.');
            } elseif ($type === 'forget_failed') {
                $id = Value::string($confirm['id'] ?? '');
                $this->actions->forgetFailedJob($id);
                $this->flashMessage('success', 'Forgot failed job #'.Format::shortId($id).'.');

                if ($closeDetail) {
                    $this->detail = null;
                }
            } elseif ($type === 'retry_batch') {
                $id = Value::string($confirm['id'] ?? '');
                $count = $this->actions->retryBatch($id);

                if ($count > 0) {
                    $this->flashMessage('success', 'Retried '.$count.' failed '.(abs($count) === 1 ? 'job' : 'jobs').' in batch #'.Format::shortId($id).'.');
                } else {
                    $this->flashMessage('info', 'No failed jobs to retry in batch #'.Format::shortId($id).'.');
                }
            } elseif ($type === 'stop_monitoring') {
                $tag = Value::string($confirm['tag'] ?? '');
                $this->actions->stopMonitoringTag($tag);
                $this->flashMessage('success', 'Stopped monitoring tag '.$tag.'.');

                if ($closeDetail) {
                    $this->detail = null;
                }
            }
        } catch (Throwable $exception) {
            $this->flashMessage('error', $exception->getMessage());
        }

        $this->refresh();
    }

    private function handleHelpKey(Key $key): void
    {
        if ($key->name === 'esc' || $key->is('?')) {
            $this->showHelp = false;

            return;
        }

        if ($key->is('q')) {
            $this->quit = true;

            return;
        }

        if ($key->is('k') || $key->name === 'up') {
            $this->helpScroll = max(0, $this->helpScroll - 1);
        } elseif ($key->is('j') || $key->name === 'down') {
            $this->helpScroll = min($this->helpMaxScroll, $this->helpScroll + 1);
        } elseif ($key->name === 'pgup' || $key->name === 'ctrl+u') {
            $this->helpScroll = max(0, $this->helpScroll - max(1, $this->lastListPageSize));
        } elseif ($key->name === 'pgdn' || $key->name === 'ctrl+d') {
            $this->helpScroll = min($this->helpMaxScroll, $this->helpScroll + max(1, $this->lastListPageSize));
        } elseif ($key->is('g') || $key->name === 'home') {
            $this->helpScroll = 0;
        } elseif ($key->is('G') || $key->name === 'end') {
            $this->helpScroll = $this->helpMaxScroll;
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
            $this->startInput('command');

            return;
        }

        if ($key->is('/')) {
            if ($this->page === 'dashboard') {
                $this->flashMessage('warning', 'Filter is not available on Dashboard.');
            } else {
                $this->startInput('filter');
            }

            return;
        }

        if ($key->is('r')) {
            $this->refresh();
            $this->flashMessage('info', 'Refreshed.');

            return;
        }

        if ($key->is('R')) {
            if ($this->page === 'failed') {
                $this->requestJobAction('retry');
            }

            return;
        }

        if ($key->is('d')) {
            if ($this->page === 'failed') {
                $this->requestJobAction('forget');
            }

            return;
        }

        if ($key->is('a')) {
            if ($this->page === 'monitoring') {
                $this->startInput('tag');
            }

            return;
        }

        if ($key->is('x')) {
            if ($this->page === 'monitoring') {
                $row = $this->selectedRow();
                $tag = $row !== null ? Value::string($row['tag'] ?? '') : '';

                if ($tag === '') {
                    $this->flashMessage('warning', 'No tag selected.');
                } else {
                    $this->requestStopMonitoring($tag);
                }
            }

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

            if ($this->page === 'metrics') {
                $this->cycleMetricKind();
            } else {
                $this->cyclePage($delta);
            }

            return;
        }

        if ($key->name === 'char' && ctype_digit($key->text) && $key->text !== '0') {
            $index = (int) $key->text - 1;

            if (isset(self::PAGES[$index])) {
                $this->navigateTo(self::PAGES[$index]);
            }

            return;
        }

        if ($key->is('[')) {
            if (in_array($this->page, ['pending', 'completed', 'silenced', 'failed'], true)) {
                $this->changeJobPage(-1);
            } elseif ($this->page === 'batches') {
                $this->changeBatchPage(-1);
            }

            return;
        }

        if ($key->is(']')) {
            if (in_array($this->page, ['pending', 'completed', 'silenced', 'failed'], true)) {
                $this->changeJobPage(1);
            } elseif ($this->page === 'batches') {
                $this->changeBatchPage(1);
            }

            return;
        }

        if ($key->name === 'enter') {
            $this->openDetail();

            return;
        }

        if ($key->name === 'esc') {
            $this->clearFilter();

            return;
        }

        if ($key->is('k') || $key->name === 'up') {
            if ($this->page === 'dashboard') {
                $this->scrollMain(-1);
            } else {
                $this->moveSelection(-1);
            }
        } elseif ($key->is('j') || $key->name === 'down') {
            if ($this->page === 'dashboard') {
                $this->scrollMain(1);
            } else {
                $this->moveSelection(1);
            }
        } elseif ($key->name === 'pgup' || $key->name === 'ctrl+u') {
            if ($this->page === 'dashboard') {
                $this->scrollMain(-max(1, $this->lastListPageSize));
            } else {
                $this->moveSelection(-max(1, $this->lastListPageSize));
            }
        } elseif ($key->name === 'pgdn' || $key->name === 'ctrl+d') {
            if ($this->page === 'dashboard') {
                $this->scrollMain(max(1, $this->lastListPageSize));
            } else {
                $this->moveSelection(max(1, $this->lastListPageSize));
            }
        } elseif ($key->is('g') || $key->name === 'home') {
            if ($this->page === 'dashboard') {
                $this->setMainScrollEdge(false);
            } else {
                $this->setSelectionEdge(false);
            }
        } elseif ($key->is('G') || $key->name === 'end') {
            if ($this->page === 'dashboard') {
                $this->setMainScrollEdge(true);
            } else {
                $this->setSelectionEdge(true);
            }
        }
    }

    private function handleDetailKey(Key $key): void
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

        if ($key->name === 'esc') {
            $this->popDetail();

            return;
        }

        $detail = $this->detail;

        if ($detail === null) {
            return;
        }

        $kind = Value::string($detail['kind'] ?? '');

        if ($key->is('R')) {
            if ($kind === 'job') {
                $this->requestJobAction('retry');
            } elseif ($kind === 'batch') {
                $this->requestBatchRetry();
            }

            return;
        }

        if ($key->is('d')) {
            if ($kind === 'job') {
                $this->requestJobAction('forget');
            }

            return;
        }

        if ($key->is('x')) {
            if ($kind === 'tag') {
                $tag = Value::string($detail['tag'] ?? '');

                if ($tag !== '') {
                    $this->requestStopMonitoring($tag);
                }
            }

            return;
        }

        if ($key->is('b')) {
            if ($kind === 'job') {
                $this->openBatchFromDetail();
            }

            return;
        }

        if ($key->is('o')) {
            if ($kind === 'job') {
                $this->openOriginalFromDetail();
            }

            return;
        }

        if (($key->name === 'left' || $key->name === 'right') && $kind === 'tag') {
            $current = Value::string($detail['tab'] ?? 'recent');
            $target = $key->name === 'left' ? 'recent' : 'failed';

            if ($target !== $current) {
                $this->switchTagTab($target);
            }

            return;
        }

        if (($key->is('[') || $key->is(']')) && $kind === 'tag') {
            $this->changeTagPage($key->is('[') ? -1 : 1);

            return;
        }

        if ($key->name === 'enter' && ($kind === 'tag' || $kind === 'batch')) {
            $this->openSelectedDetailJob();

            return;
        }

        if ($this->detailSelectable()) {
            if ($key->is('k') || $key->name === 'up') {
                $this->moveDetailSelection(-1);
            } elseif ($key->is('j') || $key->name === 'down') {
                $this->moveDetailSelection(1);
            } elseif ($key->name === 'pgup' || $key->name === 'ctrl+u') {
                $this->moveDetailSelection(-max(1, $this->lastListPageSize));
            } elseif ($key->name === 'pgdn' || $key->name === 'ctrl+d') {
                $this->moveDetailSelection(max(1, $this->lastListPageSize));
            } elseif ($key->is('g') || $key->name === 'home') {
                $this->setDetailSelectionEdge(false);
            } elseif ($key->is('G') || $key->name === 'end') {
                $this->setDetailSelectionEdge(true);
            }

            return;
        }

        if ($key->is('k') || $key->name === 'up') {
            $this->scrollDetail(-1);
        } elseif ($key->is('j') || $key->name === 'down') {
            $this->scrollDetail(1);
        } elseif ($key->name === 'pgup' || $key->name === 'ctrl+u') {
            $this->scrollDetail(-max(1, $this->lastListPageSize));
        } elseif ($key->name === 'pgdn' || $key->name === 'ctrl+d') {
            $this->scrollDetail(max(1, $this->lastListPageSize));
        } elseif ($key->is('g') || $key->name === 'home') {
            $this->setDetailScrollEdge(false);
        } elseif ($key->is('G') || $key->name === 'end') {
            $this->setDetailScrollEdge(true);
        }
    }

    private function executeCommand(string $input): void
    {
        $input = trim($input);

        if ($input === '') {
            return;
        }

        $parts = preg_split('/\s+/', $input) ?: [];
        $command = strtolower(Value::string(array_shift($parts)));
        $argument = Value::string($parts[0] ?? '');

        if (in_array($command, ['q', 'quit', 'exit'], true)) {
            $this->quit = true;

            return;
        }

        if (in_array($command, ['help', 'h', '?'], true)) {
            $this->showHelp = true;
            $this->helpScroll = 0;

            return;
        }

        if (in_array($command, ['r', 'refresh'], true)) {
            $this->refresh();
            $this->flashMessage('info', 'Refreshed.');

            return;
        }

        if (in_array($command, ['dashboard', 'overview', 'ov', 'dash', 'home'], true)) {
            $this->navigateTo('dashboard');

            return;
        }

        if (in_array($command, ['monitoring', 'tags', 'tag', 'monitor'], true)) {
            $this->navigateTo('monitoring');

            return;
        }

        if (in_array($command, ['metrics', 'metric'], true)) {
            if ($argument !== '') {
                $kind = strtolower($argument);

                if (in_array($kind, ['jobs', 'job'], true)) {
                    $this->metricsType = 'jobs';
                } elseif (in_array($kind, ['queues', 'queue'], true)) {
                    $this->metricsType = 'queues';
                } else {
                    $this->flashMessage('error', "Unknown metrics type: {$argument} (jobs|queues)");

                    return;
                }
            }

            $this->navigateTo('metrics');

            return;
        }

        if (in_array($command, ['batches', 'batch'], true)) {
            $this->navigateTo('batches');

            return;
        }

        if (in_array($command, ['pending'], true)) {
            $this->navigateTo('pending');

            return;
        }

        if (in_array($command, ['completed'], true)) {
            $this->navigateTo('completed');

            return;
        }

        if (in_array($command, ['silenced'], true)) {
            $this->navigateTo('silenced');

            return;
        }

        if (in_array($command, ['failed', 'failed-jobs'], true)) {
            $this->navigateTo('failed');

            return;
        }

        if (in_array($command, ['jobs', 'job'], true)) {
            $type = $argument !== '' ? strtolower($argument) : 'pending';

            if (in_array($type, ['pending', 'completed', 'silenced'], true)) {
                $this->navigateTo($type);

                return;
            }

            if ($type === 'failed') {
                $this->navigateTo('failed');

                return;
            }

            $this->flashMessage('error', "Unknown job type: {$type} (pending|completed|silenced|failed)");

            return;
        }

        $this->flashMessage('error', "Unknown command: {$command}");
    }

    private function selectedIndex(): int
    {
        $rows = $this->filteredRows();

        if ($rows === []) {
            return 0;
        }

        return min(max(0, Value::int($this->selection[$this->stateKey()] ?? 0)), count($rows) - 1);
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

        return $rows[$this->selectedIndex()] ?? null;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function filteredRows(): array
    {
        $key = $this->stateKey();
        $data = $this->cache[$key] ?? null;

        if ($data === null) {
            return [];
        }

        $rows = match ($this->page) {
            'monitoring' => Value::rows($data),
            'metrics' => is_array($data) ? Value::rows($data['rows'] ?? null) : [],
            'batches' => is_array($data) ? Value::rows($data['batches'] ?? null) : [],
            'pending', 'completed', 'silenced', 'failed' => is_array($data) ? Value::rows($data['jobs'] ?? null) : [],
            default => [],
        };

        if ($this->isServerSearchPage()) {
            return $rows;
        }

        $filter = mb_strtolower($this->filterFor($key), 'UTF-8');

        if ($filter === '') {
            return $rows;
        }

        $filtered = [];

        foreach ($rows as $row) {
            if (str_contains(mb_strtolower($this->searchText($row), 'UTF-8'), $filter)) {
                $filtered[] = $row;
            }
        }

        return $filtered;
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function searchText(array $row): string
    {
        if ($this->page === 'monitoring') {
            return Value::string($row['tag'] ?? '');
        }

        return Value::string($row['name'] ?? '');
    }

    private function clampSelection(): void
    {
        $key = $this->stateKey();

        if ($this->page === 'dashboard') {
            $this->scroll['dashboard'] = min(max(0, Value::int($this->scroll['dashboard'] ?? 0)), $this->dashboardMaxScroll);

            return;
        }

        $rows = $this->filteredRows();
        $count = count($rows);

        if ($count === 0) {
            $this->selection[$key] = 0;
            $this->scroll[$key] = 0;

            return;
        }

        $selection = min(max(0, Value::int($this->selection[$key] ?? 0)), $count - 1);
        $pageSize = max(1, $this->lastListPageSize);
        $offset = min(max(0, Value::int($this->scroll[$key] ?? 0)), max(0, $count - $pageSize));

        if ($selection < $offset) {
            $offset = $selection;
        } elseif ($selection >= $offset + $pageSize) {
            $offset = $selection - $pageSize + 1;
        }

        $this->selection[$key] = $selection;
        $this->scroll[$key] = max(0, min($offset, max(0, $count - $pageSize)));
    }

    private function moveSelection(int $delta): void
    {
        $rows = $this->filteredRows();

        if ($rows === []) {
            return;
        }

        $key = $this->stateKey();
        $count = count($rows);
        $selection = min(max(0, $this->selectedIndex() + $delta), $count - 1);
        $pageSize = max(1, $this->lastListPageSize);
        $offset = min(max(0, Value::int($this->scroll[$key] ?? 0)), max(0, $count - $pageSize));

        if ($selection < $offset) {
            $offset = $selection;
        } elseif ($selection >= $offset + $pageSize) {
            $offset = $selection - $pageSize + 1;
        }

        $this->selection[$key] = $selection;
        $this->scroll[$key] = max(0, min($offset, max(0, $count - $pageSize)));
    }

    private function setSelectionEdge(bool $toEnd): void
    {
        $rows = $this->filteredRows();

        if ($rows === []) {
            return;
        }

        $key = $this->stateKey();
        $count = count($rows);
        $pageSize = max(1, $this->lastListPageSize);
        $selection = $toEnd ? $count - 1 : 0;
        $this->selection[$key] = $selection;
        $this->scroll[$key] = $toEnd ? max(0, $count - $pageSize) : 0;
    }

    private function scrollMain(int $delta): void
    {
        $offset = min(max(0, Value::int($this->scroll[$this->stateKey()] ?? 0) + $delta), $this->dashboardMaxScroll);
        $this->scroll[$this->stateKey()] = $offset;
    }

    private function setMainScrollEdge(bool $toEnd): void
    {
        $this->scroll[$this->stateKey()] = $toEnd ? $this->dashboardMaxScroll : 0;
    }

    private function scrollDetail(int $delta): void
    {
        if ($this->detail === null) {
            return;
        }

        $offset = min(max(0, Value::int($this->detail['scroll'] ?? 0) + $delta), $this->detailMaxScroll);
        $this->detail['scroll'] = $offset;
    }

    private function setDetailScrollEdge(bool $toEnd): void
    {
        if ($this->detail === null) {
            return;
        }

        $this->detail['scroll'] = $toEnd ? $this->detailMaxScroll : 0;
    }

    private function moveDetailSelection(int $delta): void
    {
        if ($this->detail === null) {
            return;
        }

        $rows = $this->detailJobRows($this->detail);

        if ($rows === []) {
            return;
        }

        $selection = min(max(0, Value::int($this->detail['selection'] ?? 0) + $delta), count($rows) - 1);
        $this->detail['selection'] = $selection;
    }

    private function setDetailSelectionEdge(bool $toEnd): void
    {
        if ($this->detail === null) {
            return;
        }

        $rows = $this->detailJobRows($this->detail);

        if ($rows === []) {
            return;
        }

        $this->detail['selection'] = $toEnd ? count($rows) - 1 : 0;
    }

    private function openDetail(): void
    {
        $row = $this->selectedRow();

        if ($row === null) {
            return;
        }

        if ($this->page === 'monitoring') {
            $tag = Value::string($row['tag'] ?? '');

            if ($tag !== '') {
                $this->openTagDetail($tag);
            }

            return;
        }

        if ($this->page === 'metrics') {
            $this->openMetricDetail($row);

            return;
        }

        if ($this->page === 'batches') {
            $id = Value::string($row['id'] ?? '');

            if ($id !== '') {
                $this->openBatchDetail($id);
            }

            return;
        }

        if (in_array($this->page, ['pending', 'completed', 'silenced', 'failed'], true)) {
            $this->openJobDetail($row, $this->page, null);
        }
    }

    private function openTagDetail(string $tag, int $startingAt = 0, string $tab = 'recent'): void
    {
        try {
            $fresh = $this->data->tagDetail($tag, $tab, $startingAt, self::PAGE_SIZE);
        } catch (Throwable $exception) {
            $this->flashMessage('error', $exception->getMessage());
            $fresh = [
                'tag' => $tag,
                'type' => $tab,
                'recent_count' => 0,
                'failed_count' => 0,
                'total' => 0,
                'starting_at' => $startingAt,
                'limit' => self::PAGE_SIZE,
                'jobs' => [],
            ];
        }

        $this->detail = [
            'kind' => 'tag',
            'title' => self::PAGE_TITLES['monitoring'].' > '.$tag,
            'tag' => $tag,
            'tab' => $tab,
            'starting_at' => Value::int($fresh['starting_at'] ?? $startingAt),
            'limit' => self::PAGE_SIZE,
            'recent_count' => Value::int($fresh['recent_count'] ?? 0),
            'failed_count' => Value::int($fresh['failed_count'] ?? 0),
            'total' => Value::int($fresh['total'] ?? 0),
            'jobs' => Value::rows($fresh['jobs'] ?? null),
            'selection' => 0,
            'scroll' => 0,
        ];
    }

    /**
     * @param  array<string, mixed>|null  $return
     */
    private function openBatchDetail(string $id, ?array $return = null): void
    {
        try {
            $fresh = $this->data->batchDetail($id);
        } catch (Throwable $exception) {
            $this->flashMessage('error', $exception->getMessage());

            return;
        }

        $batch = Value::assoc($fresh['batch']);
        $name = Value::string($batch['name'] ?? '');
        $title = $name !== '' ? $name : Format::shortId($id);

        $this->pushDetail([
            'kind' => 'batch',
            'title' => self::PAGE_TITLES['batches'].' > '.$title,
            'row' => $batch,
            'extra' => ['failed_jobs' => Value::rows($fresh['failed_jobs'])],
        ], $return);
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function openMetricDetail(array $row): void
    {
        $kind = $this->metricsType;
        $name = Value::string($row['name'] ?? '');
        $snapshots = [];

        try {
            $snapshots = $this->data->metricSnapshots($kind, $name);
        } catch (Throwable $exception) {
            $this->flashMessage('error', $exception->getMessage());
        }

        $this->pushDetail([
            'kind' => 'metric',
            'title' => self::PAGE_TITLES['metrics'].' > '.($kind === 'queues' ? 'Queues' : 'Jobs').' > '.$name,
            'source' => $kind,
            'name' => $name,
            'row' => $row,
            'extra' => ['snapshots' => $snapshots],
        ], null);
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  array<string, mixed>|null  $return
     */
    private function openJobDetail(array $row, string $source, ?array $return): void
    {
        $id = Value::string($row['id'] ?? '');
        $fresh = null;

        if ($id !== '') {
            try {
                $fresh = $this->data->job($id);
            } catch (Throwable $exception) {
                $this->flashMessage('error', $exception->getMessage());
            }
        }

        $job = $fresh ?? $row;
        $name = Value::string($job['name'] ?? '');
        $failed = $source === 'failed' || Value::string($job['status'] ?? '') === 'failed';
        $title = ($failed ? 'Failed Job Preview > ' : 'Job Preview > ').Format::shortClass($name);

        $this->pushDetail([
            'kind' => 'job',
            'title' => $title,
            'source' => $failed ? 'failed' : $source,
            'row' => $job,
        ], $return);
    }

    /**
     * @param  array<string, mixed>  $detail
     * @param  array<string, mixed>|null  $return
     */
    private function pushDetail(array $detail, ?array $return): void
    {
        $detail['selection'] = 0;
        $detail['scroll'] = 0;

        if ($return !== null) {
            $parentTitle = Value::string($return['title'] ?? '');

            if ($parentTitle !== '') {
                $detail['title'] = $parentTitle.' > '.Value::string($detail['title'] ?? '');
            }

            $detail['return'] = $return;
        }

        $this->detail = $detail;
        $this->detailMaxScroll = 0;
    }

    private function popDetail(): void
    {
        if ($this->detail === null) {
            return;
        }

        $return = $this->detail['return'] ?? null;
        $this->detail = is_array($return) ? Value::assoc($return) : null;
        $this->detailMaxScroll = 0;

        if ($this->detail !== null) {
            $this->detail['scroll'] = min(max(0, Value::int($this->detail['scroll'] ?? 0)), $this->detailMaxScroll);
        }
    }

    /**
     * @param  array<string, mixed>  $detail
     * @return list<array<string, mixed>>
     */
    private function detailJobRows(array $detail): array
    {
        $kind = Value::string($detail['kind'] ?? '');

        if ($kind === 'tag') {
            return Value::rows($detail['jobs'] ?? null);
        }

        if ($kind === 'batch') {
            return Value::rows(Value::field($detail['extra'] ?? null, 'failed_jobs'));
        }

        return [];
    }

    private function detailSelectable(): bool
    {
        if ($this->detail === null) {
            return false;
        }

        $kind = Value::string($this->detail['kind'] ?? '');

        if (! in_array($kind, ['tag', 'batch'], true)) {
            return false;
        }

        return $this->detailJobRows($this->detail) !== [];
    }

    private function openSelectedDetailJob(): void
    {
        if ($this->detail === null) {
            return;
        }

        $rows = $this->detailJobRows($this->detail);

        if ($rows === []) {
            return;
        }

        $detail = $this->detail;
        $selection = min(max(0, Value::int($detail['selection'] ?? 0)), count($rows) - 1);
        $row = $rows[$selection];
        $kind = Value::string($detail['kind'] ?? '');
        $source = $kind === 'tag'
            ? (Value::string($detail['tab'] ?? 'recent') === 'failed' ? 'failed' : 'tag')
            : 'failed';

        $this->openJobDetail($row, $source, $detail);
    }

    private function openBatchFromDetail(): void
    {
        if ($this->detail === null) {
            return;
        }

        $row = Value::assoc($this->detail['row'] ?? null);
        $batchId = Value::string($row['batch_id'] ?? '');

        if ($batchId === '') {
            $this->flashMessage('warning', 'This job does not belong to a batch.');

            return;
        }

        $this->openBatchDetail($batchId, $this->detail);
    }

    private function openOriginalFromDetail(): void
    {
        if ($this->detail === null) {
            return;
        }

        $row = Value::assoc($this->detail['row'] ?? null);
        $originalId = Value::string($row['retry_of'] ?? '');

        if ($originalId === '') {
            $this->flashMessage('warning', 'This job has no original failed job.');

            return;
        }

        $this->openJobDetail(['id' => $originalId], 'failed', $this->detail);
    }

    private function switchTagTab(string $tab): void
    {
        if ($this->detail === null) {
            return;
        }

        $this->detail['tab'] = $tab === 'failed' ? 'failed' : 'recent';
        $this->detail['starting_at'] = 0;
        $this->detail['selection'] = 0;
        $this->detail['scroll'] = 0;
        $this->reloadDetail();
    }

    private function changeTagPage(int $delta): void
    {
        if ($this->detail === null) {
            return;
        }

        $total = Value::int($this->detail['total'] ?? 0);
        $limit = max(1, Value::int($this->detail['limit'] ?? self::PAGE_SIZE, self::PAGE_SIZE));
        $pages = max(1, (int) ceil($total / $limit));
        $start = max(0, Value::int($this->detail['starting_at'] ?? 0));
        $page = intdiv($start, $limit) + 1;
        $target = $page + $delta;

        if ($target < 1 || $target > $pages) {
            return;
        }

        $this->detail['starting_at'] = ($target - 1) * $limit;
        $this->detail['selection'] = 0;
        $this->detail['scroll'] = 0;
        $this->reloadDetail();
    }

    private function reloadDetail(): void
    {
        if ($this->detail === null) {
            return;
        }

        $detail = $this->detail;
        $kind = Value::string($detail['kind'] ?? '');

        try {
            if ($kind === 'tag') {
                $tag = Value::string($detail['tag'] ?? '');
                $tab = Value::string($detail['tab'] ?? 'recent') === 'failed' ? 'failed' : 'recent';
                $startingAt = max(0, Value::int($detail['starting_at'] ?? 0));
                $fresh = $this->data->tagDetail($tag, $tab, $startingAt, self::PAGE_SIZE);
                $detail['recent_count'] = Value::int($fresh['recent_count'] ?? 0);
                $detail['failed_count'] = Value::int($fresh['failed_count'] ?? 0);
                $detail['total'] = Value::int($fresh['total'] ?? 0);
                $detail['jobs'] = Value::rows($fresh['jobs'] ?? null);
                $count = count($detail['jobs']);
                $detail['selection'] = $count > 0 ? min(max(0, Value::int($detail['selection'] ?? 0)), $count - 1) : 0;
                $this->detail = $detail;
            } elseif ($kind === 'batch') {
                $row = Value::assoc($detail['row'] ?? null);
                $id = Value::string($row['id'] ?? '');

                if ($id !== '') {
                    $fresh = $this->data->batchDetail($id);
                    $detail['row'] = Value::assoc($fresh['batch']);
                    $detail['extra'] = ['failed_jobs' => Value::rows($fresh['failed_jobs'])];
                    $count = count($this->detailJobRows($detail));
                    $detail['selection'] = $count > 0 ? min(max(0, Value::int($detail['selection'] ?? 0)), $count - 1) : 0;
                    $this->detail = $detail;
                }
            } elseif ($kind === 'metric') {
                $source = Value::string($detail['source'] ?? 'jobs');
                $name = Value::string($detail['name'] ?? '');
                $detail['extra'] = ['snapshots' => $this->data->metricSnapshots($source, $name)];
                $this->detail = $detail;
            } elseif ($kind === 'job') {
                $row = Value::assoc($detail['row'] ?? null);
                $id = Value::string($row['id'] ?? '');

                if ($id !== '') {
                    $fresh = $this->data->job($id);

                    if ($fresh !== null) {
                        $detail['row'] = $fresh;
                        $this->detail = $detail;
                    }
                }
            }
        } catch (Throwable $exception) {
            $this->flashMessage('error', $exception->getMessage());
        }
    }

    private function requestJobAction(string $action): void
    {
        $row = null;
        $fromDetail = false;

        if ($this->detail !== null) {
            $detail = $this->detail;

            if (Value::string($detail['kind'] ?? '') !== 'job') {
                return;
            }

            $row = Value::assoc($detail['row'] ?? null);
            $failed = Value::string($detail['source'] ?? '') === 'failed'
                || Value::string($row['status'] ?? '') === 'failed';

            if (! $failed) {
                return;
            }

            $fromDetail = true;
        } else {
            if ($this->page !== 'failed') {
                return;
            }

            $row = $this->selectedRow();

            if ($row === null) {
                $this->flashMessage('warning', 'No failed job selected.');

                return;
            }
        }

        $this->confirmJobAction($action, $row, $fromDetail);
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

        if ($action === 'retry') {
            $this->confirm = [
                'type' => 'retry_failed',
                'id' => $id,
                'message' => 'Retry failed job #'.Format::shortId($id).'?',
                'close_detail' => false,
            ];
        } elseif ($action === 'forget') {
            $this->confirm = [
                'type' => 'forget_failed',
                'id' => $id,
                'message' => 'Forget failed job #'.Format::shortId($id).'?',
                'close_detail' => $fromDetail,
            ];
        }
    }

    private function requestBatchRetry(): void
    {
        if ($this->detail === null) {
            return;
        }

        $row = Value::assoc($this->detail['row'] ?? null);
        $id = Value::string($row['id'] ?? '');
        $failedJobs = Value::rows(Value::field($this->detail['extra'] ?? null, 'failed_jobs'));

        if ($id === '' || $failedJobs === []) {
            $this->flashMessage('warning', 'Batch has no failed jobs to retry.');

            return;
        }

        $this->confirm = [
            'type' => 'retry_batch',
            'id' => $id,
            'message' => 'Retry '.count($failedJobs).' failed '.(count($failedJobs) === 1 ? 'job' : 'jobs').' in batch #'.Format::shortId($id).'?',
            'close_detail' => false,
        ];
    }

    private function requestStopMonitoring(string $tag): void
    {
        if ($tag === '') {
            return;
        }

        $this->confirm = [
            'type' => 'stop_monitoring',
            'tag' => $tag,
            'message' => 'Stop monitoring tag '.$tag.'?',
            'close_detail' => $this->detail !== null,
        ];
    }

    private function metricsTabsLine(): string
    {
        $jobs = $this->metricsType === 'queues' ? Theme::tab('Jobs') : Theme::tabActive('Jobs');
        $queues = $this->metricsType === 'queues' ? Theme::tabActive('Queues') : Theme::tab('Queues');

        return ' '.$jobs.'  '.$queues.'  '.Theme::muted('←/→ Switch');
    }

    private function pageTitle(): string
    {
        return match ($this->page) {
            'metrics' => self::PAGE_TITLES['metrics'].' > '.($this->metricsType === 'queues' ? 'Queues' : 'Jobs'),
            'failed' => self::PAGE_TITLES['failed'],
            default => self::PAGE_TITLES[$this->page],
        };
    }

    /**
     * @return array{type: string, message: string, at: float}|null
     */
    private function flashState(): ?array
    {
        return $this->visibleFlash();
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

        if ($this->inputMode === 'tag') {
            return [
                ['Enter', 'Monitor'],
                ['Esc', 'Cancel'],
                ['Ctrl+U', 'Clear'],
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
        $kind = Value::string($detail['kind'] ?? '');
        $rows = $this->detailJobRows($detail);
        $hints = [];

        if ($this->detailSelectable()) {
            $hints[] = ['j/k', 'Move'];
            $hints[] = ['Enter', 'Open'];
        } else {
            $hints[] = ['j/k', 'Scroll'];
        }

        if ($kind === 'tag') {
            $hints[] = ['←/→', 'Tabs'];
            $hints[] = ['[', 'Prev'];
            $hints[] = [']', 'Next'];
            $hints[] = ['x', 'Stop'];
        }

        if ($kind === 'batch' && $rows !== []) {
            $hints[] = ['R', 'Retry Failed'];
        }

        if ($kind === 'job') {
            $row = Value::assoc($detail['row'] ?? null);
            $failed = Value::string($detail['source'] ?? '') === 'failed'
                || Value::string($row['status'] ?? '') === 'failed';

            if ($failed) {
                $hints[] = ['R', 'Retry'];
                $hints[] = ['d', 'Forget'];
            }

            if (Value::string($row['batch_id'] ?? '') !== '') {
                $hints[] = ['b', 'Batch'];
            }

            if (Value::string($row['retry_of'] ?? '') !== '') {
                $hints[] = ['o', 'Original'];
            }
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
        if ($this->page === 'dashboard') {
            return [
                ['j/k', 'Scroll'],
                ['g/G', 'Top/Bottom'],
                ['Tab', 'Pages'],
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

        if ($this->page === 'monitoring') {
            $hints[] = ['a', 'Monitor Tag'];
            $hints[] = ['x', 'Stop'];
        }

        if ($this->page === 'metrics') {
            $hints[] = ['←/→', 'Jobs/Queues'];
        }

        if ($this->page === 'batches') {
            $hints[] = ['[', 'Prev'];
            $hints[] = [']', 'Next'];
        }

        if (in_array($this->page, ['pending', 'completed', 'silenced', 'failed'], true)) {
            $hints[] = ['[', 'Prev'];
            $hints[] = [']', 'Next'];
        }

        if ($this->page === 'failed') {
            $hints[] = ['R', 'Retry'];
            $hints[] = ['d', 'Forget'];
            $hints[] = ['/', 'Tag Search'];
        } else {
            $hints[] = ['/', 'Filter'];
        }

        $hints[] = ['Tab', 'Pages'];
        $hints[] = ['?', 'Help'];
        $hints[] = ['q', 'Quit'];
        $hints[] = [':', 'Command'];
        $hints[] = ['r', 'Refresh'];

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

        if ($this->inputMode === 'tag') {
            return Theme::prompt('Monitor Tag: ', $this->input);
        }

        $parts = [];
        $flash = $this->flashState();

        if ($flash !== null) {
            $parts[] = Theme::flash($flash['type'], $flash['message']);
        } elseif ($summary !== null) {
            $parts[] = Theme::muted($summary);
        }

        $filter = $this->effectiveFilter();

        if ($filter !== '' && $this->page !== 'dashboard') {
            $parts[] = Theme::info(($this->page === 'failed' ? 'tag: ' : 'filter: ').$filter);
        }

        return $parts === [] ? '' : ' '.implode('  ', $parts);
    }

    /**
     * @return list<string>
     */
    private function renderMain(int $width, int $height): array
    {
        $contentHeight = max(0, $height - 4);
        $summary = null;

        if ($this->page === 'dashboard') {
            $key = $this->stateKey();
            $error = $this->errors[$key] ?? null;
            $lines = $error !== null ? $this->errorBody($error, $width) : $this->dashboardLines($width);
            $maxScroll = max(0, count($lines) - $contentHeight);
            $this->dashboardMaxScroll = $maxScroll;
            $offset = min(max(0, Value::int($this->scroll[$key] ?? 0)), $maxScroll);
            $this->scroll[$key] = $offset;
            $body = $contentHeight > 0 ? array_slice($lines, $offset, $contentHeight) : [];
            $this->lastListPageSize = max(1, $contentHeight);
            $summary = $error !== null ? 'Error' : 'Updated '.Format::time($this->lastRefreshedAt);
        } else {
            $listChrome = $this->page === 'metrics' ? 2 : 1;
            $this->lastListPageSize = max(1, $contentHeight - $listChrome);
            $body = $this->listBody($width, $contentHeight);
            $summary = $this->summaryText();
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
        $this->detailRowLineStart = null;
        $lines = $this->detailLines($detail, $width);
        $maxScroll = max(0, count($lines) - $contentHeight);
        $this->detailMaxScroll = $maxScroll;
        $offset = min(max(0, Value::int($detail['scroll'] ?? 0)), $maxScroll);

        if (array_key_exists('selection', $detail) && $this->detailRowLineStart !== null) {
            $rows = $this->detailJobRows($detail);

            if ($rows !== [] && $contentHeight > 0) {
                $selection = min(max(0, Value::int($detail['selection'] ?? 0)), count($rows) - 1);
                $selectedLine = $this->detailRowLineStart + $selection;

                if ($selectedLine < $offset) {
                    $offset = $selectedLine;
                } elseif ($selectedLine >= $offset + $contentHeight) {
                    $offset = $selectedLine - $contentHeight + 1;
                }

                $offset = min(max(0, $offset), $maxScroll);
            }
        }

        $this->detail['scroll'] = $offset;
        $body = $contentHeight > 0 ? array_slice($lines, $offset, $contentHeight) : [];
        $this->lastListPageSize = max(1, $contentHeight - 1);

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

        $lines = [$this->titleBar($title, $width), $this->tabsLine($width)];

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
        $right = ' '.date('H:i:s', $now).'  refresh '.$this->refreshInterval().'s ';

        return Theme::titleBar($left, $right, $width);
    }

    private function tabsLine(int $width): string
    {
        $labels = [];

        foreach (self::PAGES as $index => $page) {
            $labels[$page] = ($index + 1).' '.self::PAGE_TITLES[$page];
        }

        $segments = [];

        foreach ($labels as $page => $label) {
            $segments[] = $page === $this->page ? Theme::tabActive($label) : Theme::tab($label);
        }

        $line = ' '.implode(' ', $segments);

        if (Ansi::width($line) <= $width) {
            return $line;
        }

        $compact = [];

        foreach ($labels as $page => $label) {
            $compact[] = $page === $this->page
                ? Theme::tabActive($label)
                : Ansi::style($label, foreground: 252);
        }

        $line = ' '.implode(' ', $compact);

        if (Ansi::width($line) <= $width) {
            return $line;
        }

        $fitted = [];
        $used = 1;

        foreach ($labels as $page => $label) {
            $segment = $page === $this->page
                ? Theme::tabActive($label)
                : Ansi::style($label, foreground: 252);
            $segmentWidth = Ansi::width($segment);
            $gap = $fitted === [] ? 0 : 1;

            if ($used + $gap + $segmentWidth > $width) {
                continue;
            }

            $fitted[] = $segment;
            $used += $gap + $segmentWidth;
        }

        return ' '.implode(' ', $fitted);
    }

    /**
     * @return list<string>
     */
    private function dashboardLines(int $width): array
    {
        $data = $this->cache['dashboard'] ?? null;

        if (! is_array($data)) {
            return [' '.Theme::muted('Loading...')];
        }

        $stats = Value::assoc($data['stats'] ?? null);
        $workload = Value::rows($data['workload'] ?? null);
        $masters = Value::rows($data['masters'] ?? null);
        $status = Value::string($stats['status'] ?? 'inactive');
        $pausedMasters = Value::int($stats['paused_masters'] ?? 0);
        $recentMinutes = Value::int($stats['recent_period_minutes'] ?? 0);
        $failedMinutes = Value::int($stats['failed_period_minutes'] ?? 0);
        $waitSeconds = self::floatOrNull($stats['wait_seconds'] ?? null);
        $waitQueue = Value::string($stats['wait_queue'] ?? '');
        $waitValue = '-';

        if ($waitSeconds !== null) {
            $waitValue = Format::duration($waitSeconds);
            $queueName = $this->waitQueueName($waitQueue);

            if ($queueName !== '') {
                $waitValue .= ' ('.$queueName.')';
            }
        }

        $failedJobs = Value::int($stats['failed_jobs'] ?? 0);
        $cells = [
            ['label' => 'Jobs Per Minute', 'value' => Value::string($stats['jobs_per_minute'] ?? 0), 'color' => null],
            ['label' => 'Jobs Past '.$this->periodLabel($recentMinutes, 'Hour'), 'value' => Value::string($stats['recent_jobs'] ?? 0), 'color' => null],
            ['label' => 'Failed Jobs Past '.$this->periodLabel($failedMinutes, '7 Days'), 'value' => Value::string($failedJobs), 'color' => $failedJobs > 0 ? 203 : null],
            ['label' => 'Status', 'value' => $this->statusLabel($status, $pausedMasters), 'color' => Theme::statusColor($status)],
            ['label' => 'Total Processes', 'value' => Value::string($stats['processes'] ?? 0), 'color' => null],
            ['label' => 'Max Wait Time', 'value' => $waitValue, 'color' => null],
            ['label' => 'Max Runtime', 'value' => Value::dash($stats['queue_with_max_runtime'] ?? null), 'color' => null],
            ['label' => 'Max Throughput', 'value' => Value::dash($stats['queue_with_max_throughput'] ?? null), 'color' => null],
        ];

        $lines = [Theme::section('OVERVIEW')];
        $columnWidth = max(12, intdiv(max(20, $width), 4));
        $cellWidth = max(8, $columnWidth - 1);

        foreach (array_chunk($cells, 4) as $chunk) {
            $labelLine = '';
            $valueLine = '';

            foreach ($chunk as $cell) {
                $labelLine .= ' '.Theme::muted(Format::pad(Value::string($cell['label']), $cellWidth));
                $color = $cell['color'];
                $value = Format::pad(Value::string($cell['value']), $cellWidth);
                $valueLine .= ' '.Ansi::style($value, foreground: is_int($color) ? $color : 231, bold: true);
            }

            $lines[] = $labelLine;
            $lines[] = rtrim($valueLine);
        }

        if ($workload !== []) {
            $lines[] = '';
            $lines[] = Theme::section('CURRENT WORKLOAD');
            $displayRows = [];

            foreach ($workload as $queue) {
                $displayRows[] = [
                    'name' => str_replace(',', ', ', Value::string($queue['name'] ?? '')),
                    'jobs' => Value::string($queue['length'] ?? 0),
                    'processes' => Value::string($queue['processes'] ?? 0),
                    'wait' => Format::duration(self::floatOrNull($queue['wait'] ?? null)),
                ];

                foreach (Value::rows($queue['split_queues'] ?? null) as $split) {
                    $displayRows[] = [
                        'name' => '  > '.str_replace(',', ', ', Value::string($split['name'] ?? '')),
                        'jobs' => Value::string($split['length'] ?? 0),
                        'processes' => '-',
                        'wait' => Format::duration(self::floatOrNull($split['wait'] ?? null)),
                    ];
                }
            }

            $columns = [
                ['label' => 'QUEUE'],
                ['label' => 'JOBS', 'width' => 8],
                ['label' => 'PROCESSES', 'width' => 10],
                ['label' => 'WAIT', 'width' => 10],
            ];
            $widths = $this->resolveWidths($columns, $width);
            $lines[] = $this->headerLine($columns, $widths);

            foreach ($displayRows as $row) {
                $name = Value::string($row['name']);
                $colors = [str_starts_with($name, '  > ') ? 244 : null, null, null, null];
                $lines[] = $this->formatRow([
                    $name,
                    Value::string($row['jobs']),
                    Value::string($row['processes']),
                    Value::string($row['wait']),
                ], $colors, $widths, $width, false);
            }
        }

        foreach ($masters as $master) {
            $lines[] = '';
            $name = Value::string($master['name'] ?? '');
            $masterStatus = Value::string($master['status'] ?? 'inactive');
            $bodyStatus = $this->statusLabel($masterStatus, 0);
            $lines[] = ' '.Theme::section('MASTER '.$name).'  '
                .Ansi::style($bodyStatus, foreground: Theme::statusColor($masterStatus), bold: true);

            $supervisors = Value::rows($master['supervisor_rows'] ?? null);

            if ($supervisors === []) {
                $lines[] = ' '.Theme::muted('No supervisors.');

                continue;
            }

            $displaySupervisors = [];

            foreach ($supervisors as $supervisor) {
                $supervisorName = Value::string($supervisor['name'] ?? '');

                if ($name !== '' && str_starts_with($supervisorName, $name.':')) {
                    $supervisorName = substr($supervisorName, strlen($name) + 1);
                }

                $supervisorStatus = Value::string($supervisor['status'] ?? 'inactive');

                if ($supervisorStatus !== 'running') {
                    $supervisorName .= ' ['.$supervisorStatus.']';
                }

                $options = Value::assoc($supervisor['options'] ?? null);
                $queueRaw = Value::string($options['queue'] ?? '');
                $balance = Value::string($options['balance'] ?? '');

                $displaySupervisors[] = [
                    'name' => $supervisorName,
                    'status' => $supervisorStatus,
                    'connection' => Value::dash($options['connection'] ?? null),
                    'queues' => $queueRaw !== '' ? str_replace(',', ', ', $queueRaw) : '-',
                    'processes' => Value::string(Value::sumInts($supervisor['processes'] ?? null)),
                    'balancing' => $balance !== '' ? ucfirst($balance) : 'Disabled',
                ];
            }

            $columns = [
                ['label' => 'SUPERVISOR'],
                ['label' => 'CONNECTION', 'width' => 14],
                ['label' => 'QUEUES', 'width' => 20],
                ['label' => 'PROCESSES', 'width' => 9],
                ['label' => 'BALANCING', 'width' => 10],
            ];
            $widths = $this->resolveWidths($columns, $width);
            $lines[] = $this->headerLine($columns, $widths);

            foreach ($displaySupervisors as $row) {
                $colors = [Theme::statusColor(Value::string($row['status'])), null, null, null, null];
                $lines[] = $this->formatRow([
                    Value::string($row['name']),
                    Value::string($row['connection']),
                    Value::string($row['queues']),
                    Value::string($row['processes']),
                    Value::string($row['balancing']),
                ], $colors, $widths, $width, false);
            }
        }

        return $lines;
    }

    private function periodLabel(int $minutes, string $fallback): string
    {
        if ($minutes <= 0) {
            return $fallback;
        }

        if ($minutes % 1440 === 0) {
            $days = intdiv($minutes, 1440);

            return $days === 1 ? 'Day' : $days.' Days';
        }

        if ($minutes % 60 === 0) {
            $hours = intdiv($minutes, 60);

            return $hours === 1 ? 'Hour' : $hours.' Hours';
        }

        return $minutes === 1 ? 'Minute' : $minutes.' Minutes';
    }

    private function statusLabel(string $status, int $pausedMasters): string
    {
        $label = match ($status) {
            'running' => 'Active',
            'paused' => 'Paused',
            'inactive' => 'Inactive',
            default => ucfirst($status),
        };

        if ($status === 'running' && $pausedMasters > 0) {
            $label .= ' ('.$pausedMasters.' paused)';
        }

        return $label;
    }

    private function waitQueueName(string $queue): string
    {
        if ($queue === '') {
            return '';
        }

        $parts = explode(':', $queue);

        return count($parts) > 1 ? $parts[1] : $parts[0];
    }

    private function summaryText(): string
    {
        $key = $this->stateKey();

        if (($this->errors[$key] ?? null) !== null) {
            return 'Error';
        }

        $data = $this->cache[$key] ?? null;

        if ($data === null) {
            return 'Loading...';
        }

        if ($this->page === 'batches') {
            if (is_array($data) && is_string($data['error'] ?? null)) {
                return 'Error';
            }

            $count = count($this->filteredRows());

            return $count.' '.($count === 1 ? 'batch' : 'batches').' · Page '.$this->batchPage();
        }

        if (in_array($this->page, ['pending', 'completed', 'silenced', 'failed'], true)) {
            $total = is_array($data) ? Value::int($data['total'] ?? 0) : 0;
            $rows = $this->filteredRows();
            $offset = $this->jobOffset();
            $page = $offset < 0 ? 1 : intdiv($offset + 1, self::PAGE_SIZE) + 1;
            $pages = max(1, (int) ceil($total / self::PAGE_SIZE));
            $noun = match ($this->page) {
                'pending' => 'pending jobs',
                'completed' => 'completed jobs',
                'silenced' => 'silenced jobs',
                default => 'failed jobs',
            };

            return count($rows).' of '.$total.' '.$noun.' · Page '.$page.'/'.$pages;
        }

        $count = count($this->filteredRows());

        return $count.' '.($count === 1 ? 'item' : 'items').' · Updated '.Format::time($this->lastRefreshedAt);
    }

    /**
     * @return list<string>
     */
    private function listBody(int $width, int $contentHeight): array
    {
        $key = $this->stateKey();
        $error = $this->errors[$key] ?? null;
        $prefix = $this->page === 'metrics' ? [$this->metricsTabsLine()] : [];

        if ($error !== null) {
            return [...$prefix, ...$this->errorBody($error, $width)];
        }

        $data = $this->cache[$key] ?? null;

        if ($data === null) {
            return [...$prefix, ' '.Theme::muted('Loading...')];
        }

        if ($this->page === 'batches' && is_array($data) && is_string($data['error'] ?? null)) {
            return $this->errorBody($data['error'], $width);
        }

        $rows = $this->filteredRows();

        if ($rows === []) {
            $filter = $this->effectiveFilter();
            $message = $filter !== '' ? 'No resources match filter "'.$filter.'".' : $this->emptyMessage();

            return [...$prefix, ' '.Theme::muted($message)];
        }

        $pageSize = max(1, $contentHeight - count($prefix) - 1);
        $columns = $this->columnsFor();
        $widths = $this->resolveWidths($columns, $width);
        $offset = min(max(0, Value::int($this->scroll[$key] ?? 0)), max(0, count($rows) - $pageSize));
        $this->scroll[$key] = $offset;
        $selected = $this->selectedIndex();
        $lines = [...$prefix, $this->headerLine($columns, $widths)];

        foreach (array_slice($rows, $offset, $pageSize) as $relative => $row) {
            $index = $offset + $relative;
            $lines[] = $this->formatRow(
                $this->rowCells($row),
                $this->rowColors($row),
                $widths,
                $width,
                $index === $selected,
            );
        }

        return $lines;
    }

    /**
     * @return array{label: string, width?: int}
     */
    private function column(string $label, ?int $width = null): array
    {
        $column = ['label' => $label];

        if ($width !== null) {
            $column['width'] = $width;
        }

        return $column;
    }

    /**
     * @return list<array{label: string, width?: int}>
     */
    private function columnsFor(): array
    {
        return match ($this->page) {
            'monitoring' => [$this->column('TAG'), $this->column('JOBS', 8)],
            'metrics' => [$this->column($this->metricsType === 'queues' ? 'QUEUE' : 'JOB')],
            'batches' => [
                $this->column('BATCH'),
                $this->column('STATUS', 12),
                $this->column('SIZE', 7),
                $this->column('COMPLETION', 11),
                $this->column('CREATED', 19),
            ],
            'pending' => [
                $this->column('JOB'),
                $this->column('QUEUE', 14),
                $this->column('TAGS', 32),
                $this->column('QUEUED', 19),
            ],
            'completed', 'silenced' => [
                $this->column('JOB'),
                $this->column('QUEUE', 12),
                $this->column('TAGS', 32),
                $this->column('QUEUED', 19),
                $this->column('COMPLETED', 19),
                $this->column('RUNTIME', 9),
            ],
            'failed' => [
                $this->column('JOB'),
                $this->column('QUEUE', 12),
                $this->column('ATTEMPTS', 8),
                $this->column('TAGS', 16),
                $this->column('RETRY OF', 10),
                $this->column('RUNTIME', 9),
                $this->column('FAILED', 19),
                $this->column('RETRY', 7),
            ],
            default => [],
        };
    }

    /**
     * @param  array<string, mixed>  $row
     * @return list<string>
     */
    private function rowCells(array $row): array
    {
        return match ($this->page) {
            'monitoring' => [
                Value::string($row['tag'] ?? ''),
                Value::string($row['count'] ?? 0),
            ],
            'metrics' => [Value::string($row['name'] ?? '')],
            'batches' => [
                $this->batchTitle($row),
                $this->batchStatus($row),
                Value::string($row['total_jobs'] ?? 0),
                Value::string($row['progress'] ?? 0).'%',
                Format::date(self::floatOrNull($row['created_at'] ?? null)),
            ],
            'pending' => [
                $this->jobDisplayName($row),
                Value::dash($row['queue'] ?? null),
                $this->tagsCell($this->tagStrings($row['tags'] ?? null)),
                Format::date(self::floatOrNull($row['pushed_at'] ?? null)),
            ],
            'completed', 'silenced' => [
                $this->jobDisplayName($row),
                Value::dash($row['queue'] ?? null),
                $this->tagsCell($this->tagStrings($row['tags'] ?? null)),
                Format::date(self::floatOrNull($row['pushed_at'] ?? null)),
                Format::date(self::floatOrNull($row['completed_at'] ?? null)),
                Format::seconds(self::floatOrNull($row['runtime'] ?? null)),
            ],
            'failed' => [
                $this->failedJobCell($row),
                Value::dash($row['queue'] ?? null),
                ($row['attempts'] ?? null) === null ? '-' : Value::string($row['attempts']),
                $this->tagsCell($this->tagStrings($row['tags'] ?? null)),
                $this->retryOfCell($row),
                Format::seconds(self::floatOrNull($row['runtime'] ?? null)),
                Format::date(self::floatOrNull($row['failed_at'] ?? null)),
                $this->retryState($row),
            ],
            default => [],
        };
    }

    /**
     * @param  array<string, mixed>  $row
     * @return list<int|null>
     */
    private function rowColors(array $row): array
    {
        return match ($this->page) {
            'monitoring' => [null, 39],
            'batches' => [null, $this->batchStatusColor($this->batchStatus($row)), null, null, null],
            'failed' => [
                null,
                null,
                null,
                null,
                null,
                null,
                null,
                $this->retryState($row) === 'Done' ? 42 : 39,
            ],
            default => array_fill(0, count($this->rowCells($row)), null),
        };
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function batchTitle(array $row): string
    {
        $name = Value::string($row['name'] ?? '');

        return $name !== '' ? $name : Value::string($row['id'] ?? '');
    }

    /**
     * @param  array<string, mixed>  $batch
     */
    private function batchStatus(array $batch): string
    {
        if (($batch['cancelled_at'] ?? null) !== null) {
            return 'Cancelled';
        }

        $total = Value::int($batch['total_jobs'] ?? 0);
        $pending = Value::int($batch['pending_jobs'] ?? 0);
        $failed = Value::int($batch['failed_jobs'] ?? 0);
        $processed = $total - $pending;

        if ($failed > 0 && $processed < $total) {
            return 'Failures';
        }

        if ($processed === $total) {
            return 'Finished';
        }

        if ($pending > 0 && $failed === 0) {
            return 'Pending';
        }

        return '-';
    }

    private function batchStatusColor(string $status): int
    {
        return match ($status) {
            'Failures' => 203,
            'Finished' => 42,
            'Pending' => 214,
            'Cancelled' => 244,
            default => 250,
        };
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function jobDisplayName(array $row): string
    {
        $name = Format::shortClass(Value::string($row['name'] ?? ''));

        if ($this->showDelayedBadge($row)) {
            $name .= ' [Delayed]';
        }

        return $name;
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function showDelayedBadge(array $row): bool
    {
        $delayed = ($row['delayed'] ?? null) === true
            || Value::string($row['delayed_until'] ?? '') !== '';
        $status = Value::string($row['status'] ?? '');

        return $delayed && in_array($status, ['pending', 'reserved'], true);
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function failedJobCell(array $row): string
    {
        $cell = Format::shortClass(Value::string($row['name'] ?? ''));

        if (Value::rows($row['retried_by'] ?? null) !== []) {
            $cell .= ' [Retried]';
        }

        if ($this->showDelayedBadge($row)) {
            $cell .= ' [Delayed]';
        }

        return $cell;
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function retryOfCell(array $row): string
    {
        $retryOf = Value::string($row['retry_of'] ?? '');

        return $retryOf !== '' ? Format::shortId($retryOf) : '-';
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function retryState(array $row): string
    {
        foreach (Value::rows($row['retried_by'] ?? null) as $retry) {
            if (Value::string($retry['status'] ?? '') === 'completed') {
                return 'Done';
            }
        }

        return 'Retry';
    }

    /**
     * @return list<string>
     */
    private function tagStrings(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        $tags = [];

        foreach ($value as $tag) {
            $name = Value::string($tag);

            if ($name !== '') {
                $tags[] = $name;
            }
        }

        return array_values(array_unique($tags));
    }

    /**
     * @param  list<string>  $tags
     */
    private function tagsCell(array $tags): string
    {
        if ($tags === []) {
            return '-';
        }

        $visible = array_slice($tags, 0, 3);
        $text = implode(', ', $visible);

        if (count($tags) > 3) {
            $text .= ' +'.(count($tags) - 3).' more';
        }

        return $text;
    }

    private function emptyMessage(): string
    {
        return match ($this->page) {
            'monitoring' => "You're not monitoring any tags.",
            'metrics' => $this->metricsType === 'queues' ? "There aren't any queues." : "There aren't any jobs.",
            'batches' => "There aren't any batches.",
            'pending' => "There aren't any pending jobs.",
            'completed' => "There aren't any completed jobs.",
            'silenced' => "There aren't any silenced jobs.",
            'failed' => "There aren't any failed jobs.",
            default => 'No resources.',
        };
    }

    /**
     * @return list<string>
     */
    private function errorBody(string $message, int $width): array
    {
        $lines = [' '.Theme::error('Error:')];

        foreach (Format::wrap($message, max(10, $width - 3)) as $part) {
            $lines[] = '  '.Theme::error($part);
        }

        return $lines;
    }

    /**
     * @param  array<string, mixed>  $detail
     * @return list<string>
     */
    private function detailLines(array $detail, int $width): array
    {
        return match (Value::string($detail['kind'] ?? '')) {
            'job' => $this->jobDetailLines($detail, $width),
            'metric' => $this->metricDetailLines($detail, $width),
            'tag' => $this->tagDetailLines($detail, $width),
            'batch' => $this->batchDetailLines($detail, $width),
            default => [' '.Theme::muted('No detail available.')],
        };
    }

    /**
     * @param  array<string, mixed>  $detail
     * @return list<string>
     */
    private function jobDetailLines(array $detail, int $width): array
    {
        $row = Value::assoc($detail['row'] ?? null);
        $failed = Value::string($detail['source'] ?? '') === 'failed'
            || Value::string($row['status'] ?? '') === 'failed';

        return $failed
            ? $this->failedJobDetailLines($row, $width)
            : $this->recentJobDetailLines($row, $width);
    }

    /**
     * @param  array<string, mixed>  $row
     * @return list<string>
     */
    private function recentJobDetailLines(array $row, int $width): array
    {
        $lines = [];
        $lines[] = $this->detailField('ID', Value::dash($row['id'] ?? null));
        $lines[] = $this->detailField('Job', Value::dash($row['name'] ?? null));
        $lines[] = $this->detailField('Connection', Value::dash($row['connection'] ?? null));
        $lines[] = $this->detailField('Queue', Value::dash($row['queue'] ?? null));
        $lines[] = $this->detailField('Pushed', Format::date(self::floatOrNull($row['pushed_at'] ?? null)));

        $batchId = Value::string($row['batch_id'] ?? '');

        if ($batchId !== '') {
            $lines[] = $this->detailField('Batch', $batchId);
        }

        $delayedUntil = Value::string($row['delayed_until'] ?? '');

        if ($delayedUntil !== '') {
            $lines[] = $this->detailField('Delayed Until', $delayedUntil);
        }

        $lines[] = $this->detailField('Completed', Format::date(self::floatOrNull($row['completed_at'] ?? null)));

        $this->appendJsonSection($lines, 'DATA', $row['data'] ?? [], $width);

        $tags = $this->tagStrings($row['tags'] ?? null);

        if ($tags !== []) {
            $this->appendJsonSection($lines, 'TAGS', $tags, $width);
        }

        return $lines;
    }

    /**
     * @param  array<string, mixed>  $row
     * @return list<string>
     */
    private function failedJobDetailLines(array $row, int $width): array
    {
        $lines = [];
        $retries = Value::rows($row['retried_by'] ?? null);
        $attempts = $row['attempts'] ?? null;
        $tags = $this->tagStrings($row['tags'] ?? null);
        $retryOf = Value::string($row['retry_of'] ?? '');
        $batchId = Value::string($row['batch_id'] ?? '');

        $lines[] = $this->detailField('ID', Value::dash($row['id'] ?? null));
        $lines[] = $this->detailField('Job', Value::dash($row['name'] ?? null));
        $lines[] = $this->detailField('Connection', Value::dash($row['connection'] ?? null));
        $lines[] = $this->detailField('Queue', Value::dash($row['queue'] ?? null));
        $lines[] = $this->detailField('Attempts', $attempts === null ? '-' : Value::string($attempts));
        $lines[] = $this->detailField('Retries', (string) count($retries));

        if ($retryOf !== '') {
            $lines[] = $this->detailField('Retry of ID', $retryOf);
        }

        $lines[] = $this->detailField('Tags', $tags === [] ? '-' : implode(', ', $tags));

        if ($batchId !== '') {
            $lines[] = $this->detailField('Batch', $batchId);
        }

        $lines[] = $this->detailField('Pushed', Format::date(self::floatOrNull($row['pushed_at'] ?? null)));
        $lines[] = $this->detailField('Failed', Format::date(self::floatOrNull($row['failed_at'] ?? null)));

        $lines[] = '';
        $lines[] = Theme::section('EXCEPTION');
        $exception = Value::string($row['exception'] ?? '');

        if (trim($exception) === '') {
            $lines[] = '  '.Theme::muted('No exception recorded.');
        } else {
            foreach ($this->indentLines($exception, max(10, $width - 3)) as $part) {
                $lines[] = '  '.Ansi::style($part, foreground: 203);
            }
        }

        $this->appendJsonSection($lines, 'EXCEPTION CONTEXT', $row['context'] ?? null, $width);
        $this->appendJsonSection($lines, 'DATA', $row['data'] ?? [], $width);

        if ($retries !== []) {
            $lines[] = '';
            $lines[] = Theme::section('RECENT RETRIES ('.count($retries).')');
            $retryColumns = [
                $this->column('STATUS', 11),
                $this->column('ID'),
                $this->column('RETRY TIME', 19),
            ];
            $retryWidths = $this->resolveWidths($retryColumns, $width);
            $lines[] = $this->headerLine($retryColumns, $retryWidths);

            foreach ($retries as $retry) {
                $status = Value::string($retry['status'] ?? '');
                $statusText = $status !== '' ? ucfirst($status) : '-';
                $lines[] = $this->formatRow([
                    $statusText,
                    Value::dash($retry['id'] ?? null),
                    Format::date(self::floatOrNull($retry['retried_at'] ?? null)),
                ], [Theme::statusColor($status), null, null], $retryWidths, $width, false);
            }
        }

        return $lines;
    }

    /**
     * @param  array<string, mixed>  $detail
     * @return list<string>
     */
    private function metricDetailLines(array $detail, int $width): array
    {
        $name = Value::string($detail['name'] ?? '');
        $snapshots = Value::rows(Value::field($detail['extra'] ?? null, 'snapshots'));
        $lines = $this->metricSectionLines('THROUGHPUT', $name, 'throughput', $snapshots, $width);
        $lines[] = '';
        $lines = array_merge($lines, $this->metricSectionLines('RUNTIME', $name, 'runtime', $snapshots, $width));

        return $lines;
    }

    /**
     * @param  list<array<string, mixed>>  $snapshots
     * @return list<string>
     */
    private function metricSectionLines(string $title, string $name, string $attribute, array $snapshots, int $width): array
    {
        $lines = [Theme::section($title.' - '.$name)];
        $groups = [];

        foreach ($snapshots as $snapshot) {
            $time = self::floatOrNull($snapshot['time'] ?? null);

            if ($time === null || $time <= 0) {
                continue;
            }

            $label = date('M-j g:iA', (int) $time);

            if (! isset($groups[$label])) {
                $groups[$label] = ['throughput' => 0.0, 'runtime' => 0.0];
            }

            $groups[$label]['throughput'] += (float) Value::int($snapshot['throughput'] ?? 0);
            $groups[$label]['runtime'] += Value::float($snapshot['runtime'] ?? 0.0);
        }

        if ($groups === []) {
            $lines[] = ' '.Theme::muted('Not Enough Data');

            return $lines;
        }

        $values = [];

        foreach ($groups as $label => $group) {
            $values[$label] = $attribute === 'throughput' ? $group['throughput'] : $group['runtime'];
        }

        $max = max($values);
        $labelWidth = 14;
        $valueWidth = 12;
        $barWidth = max(4, min(24, $width - 1 - $labelWidth - 1 - $valueWidth - 1));

        foreach ($values as $label => $value) {
            $display = $attribute === 'throughput'
                ? (string) (int) round($value)
                : Format::seconds($value);
            $barLength = $max > 0 ? (int) max(0, round($value / $max * $barWidth)) : 0;
            $bar = $barLength > 0 ? str_repeat('#', $barLength) : '';
            $lines[] = ' '.Theme::muted(Format::pad($label, $labelWidth))
                .' '.Ansi::style(Format::pad($display, $valueWidth), foreground: 231, bold: true)
                .' '.Theme::accent($bar);
        }

        return $lines;
    }

    /**
     * @param  array<string, mixed>  $detail
     * @return list<string>
     */
    private function tagDetailLines(array $detail, int $width): array
    {
        $tag = Value::string($detail['tag'] ?? '');
        $tab = Value::string($detail['tab'] ?? 'recent') === 'failed' ? 'failed' : 'recent';
        $jobs = Value::rows($detail['jobs'] ?? null);
        $recentCount = Value::int($detail['recent_count'] ?? 0);
        $failedCount = Value::int($detail['failed_count'] ?? 0);
        $total = Value::int($detail['total'] ?? count($jobs));
        $startingAt = max(0, Value::int($detail['starting_at'] ?? 0));
        $limit = max(1, Value::int($detail['limit'] ?? self::PAGE_SIZE, self::PAGE_SIZE));
        $page = intdiv($startingAt, $limit) + 1;
        $pages = max(1, (int) ceil($total / $limit));

        $recentTab = $tab === 'recent'
            ? Theme::tabActive('Recent Jobs ('.$recentCount.')')
            : Theme::tab('Recent Jobs ('.$recentCount.')');
        $failedTab = $tab === 'failed'
            ? Theme::tabActive('Failed Jobs ('.$failedCount.')')
            : Theme::tab('Failed Jobs ('.$failedCount.')');

        $lines = [];
        $lines[] = ' '.$recentTab.'  '.$failedTab;
        $lines[] = ' '.Theme::muted(($tab === 'failed' ? 'Recent Failed Jobs' : 'Recent Jobs').' for "'.$tag.'" · Page '.$page.'/'.$pages.' · '.$total.' '.($tab === 'failed' ? 'failed jobs' : 'jobs'));
        $lines[] = '';

        if ($jobs === []) {
            $lines[] = ' '.Theme::muted($tab === 'failed' ? "There aren't any failed jobs for this tag." : "There aren't any jobs for this tag.");

            return $lines;
        }

        $columns = $tab === 'failed'
            ? [
                $this->column('JOB'),
                $this->column('QUEUE', 14),
                $this->column('TAGS', 32),
                $this->column('QUEUED', 19),
                $this->column('FAILED', 19),
            ]
            : [
                $this->column('JOB'),
                $this->column('QUEUE', 14),
                $this->column('TAGS', 32),
                $this->column('QUEUED', 19),
                $this->column('COMPLETED', 19),
                $this->column('RUNTIME', 9),
            ];

        $widths = $this->resolveWidths($columns, $width);
        $lines[] = $this->headerLine($columns, $widths);
        $start = count($lines);
        $selection = min(max(0, Value::int($detail['selection'] ?? 0)), count($jobs) - 1);

        foreach ($jobs as $index => $row) {
            $tags = $this->tagsCell($this->tagStrings($row['tags'] ?? null));
            $cells = $tab === 'failed'
                ? [
                    $this->jobDisplayName($row),
                    Value::dash($row['queue'] ?? null),
                    $tags,
                    Format::date(self::floatOrNull($row['pushed_at'] ?? null)),
                    Format::date(self::floatOrNull($row['failed_at'] ?? null)),
                ]
                : [
                    $this->jobDisplayName($row),
                    Value::dash($row['queue'] ?? null),
                    $tags,
                    Format::date(self::floatOrNull($row['pushed_at'] ?? null)),
                    Format::date(self::floatOrNull($row['completed_at'] ?? null)),
                    Format::seconds(self::floatOrNull($row['runtime'] ?? null)),
                ];
            $lines[] = $this->formatRow($cells, array_fill(0, count($cells), null), $widths, $width, $index === $selection);
        }

        $this->detailRowLineStart = $start;

        return $lines;
    }

    /**
     * @param  array<string, mixed>  $detail
     * @return list<string>
     */
    private function batchDetailLines(array $detail, int $width): array
    {
        $row = Value::assoc($detail['row'] ?? null);
        $status = $this->batchStatus($row);
        $id = Value::string($row['id'] ?? '');
        $lines = [];
        $badge = Ansi::style(' '.$status.' ', foreground: 16, background: $this->batchStatusColor($status), bold: true);
        $lines[] = $this->detailField('ID', Value::dash($id).'  '.$badge);

        $name = Value::string($row['name'] ?? '');

        if ($name !== '') {
            $lines[] = $this->detailField('Name', $name);
        }

        $options = Value::assoc($row['options'] ?? null);
        $queue = Value::string($options['queue'] ?? '');

        if ($queue !== '') {
            $lines[] = $this->detailField('Queue', $queue);
        }

        $connection = Value::string($options['connection'] ?? '');

        if ($connection !== '') {
            $lines[] = $this->detailField('Connection', $connection);
        }

        $lines[] = $this->detailField('Created', Format::date(self::floatOrNull($row['created_at'] ?? null)));

        $finishedAt = self::floatOrNull($row['finished_at']);

        if ($finishedAt !== null) {
            $lines[] = $this->detailField('Finished', Format::date($finishedAt));
        }

        $cancelledAt = self::floatOrNull($row['cancelled_at']);

        if ($cancelledAt !== null) {
            $lines[] = $this->detailField('Cancelled', Format::date($cancelledAt));
        }

        $total = Value::int($row['total_jobs'] ?? 0);
        $processed = Value::int($row['processed_jobs'] ?? 0);
        $progress = Value::int($row['progress'] ?? 0);
        $lines[] = $this->detailField('Total Jobs', (string) $total);
        $lines[] = $this->detailField('Pending Jobs', Value::string($row['pending_jobs'] ?? 0));
        $lines[] = $this->detailField('Failed Jobs', Value::string($row['failed_jobs'] ?? 0));
        $lines[] = $this->detailField('Processed Jobs (Including Failed)', $processed.' ('.$progress.'%)');

        $failedJobs = Value::rows(Value::field($detail['extra'] ?? null, 'failed_jobs'));

        if ($failedJobs !== []) {
            $lines[] = '';
            $lines[] = Theme::section('FAILED JOBS ('.count($failedJobs).')');
            $columns = [
                $this->column('JOB'),
                $this->column('RUNTIME', 10),
                $this->column('FAILED', 19),
            ];
            $widths = $this->resolveWidths($columns, $width);
            $lines[] = $this->headerLine($columns, $widths);
            $start = count($lines);
            $selection = min(max(0, Value::int($detail['selection'] ?? 0)), count($failedJobs) - 1);

            foreach ($failedJobs as $index => $failedJob) {
                $lines[] = $this->formatRow([
                    Format::shortClass(Value::string($failedJob['name'] ?? '')),
                    Format::seconds(self::floatOrNull($failedJob['runtime'] ?? null)),
                    Format::date(self::floatOrNull($failedJob['failed_at'] ?? null)),
                ], [null, null, null], $widths, $width, $index === $selection);
            }

            $this->detailRowLineStart = $start;
        }

        return $lines;
    }

    private function detailField(string $label, string $value): string
    {
        $labelWidth = max(24, mb_strwidth($label, 'UTF-8') + 2);

        return ' '.Ansi::style(Format::pad($label, $labelWidth), foreground: 244).' '.$value;
    }

    /**
     * @param  list<string>  $lines
     */
    private function appendJsonSection(array &$lines, string $title, mixed $value, int $width): void
    {
        $lines[] = '';
        $lines[] = Theme::section($title);

        foreach ($this->indentLines(Format::json($value), max(10, $width - 3)) as $part) {
            $lines[] = '  '.$part;
        }
    }

    /**
     * @return list<string>
     */
    private function indentLines(string $text, int $width): array
    {
        $lines = [];
        $normalized = str_replace(["\r\n", "\r"], "\n", $text);

        foreach (explode("\n", $normalized) as $line) {
            foreach (Format::wrap($line, max(1, $width)) as $wrapped) {
                $lines[] = $wrapped;
            }
        }

        return $lines;
    }

    /**
     * @return list<string>
     */
    private function helpLines(int $width): array
    {
        $entries = [
            'PAGES' => [
                '1 Dashboard' => 'Overview stats, current workload and masters',
                '2 Monitoring' => 'Monitored tags with recent and failed jobs',
                '3 Metrics' => 'Jobs and queues throughput/runtime previews',
                '4 Batches' => 'Job batches, progress, failed jobs and retry',
                '5 Pending Jobs' => 'Jobs waiting or reserved for processing',
                '6 Completed Jobs' => 'Recently completed jobs',
                '7 Silenced Jobs' => 'Silenced jobs',
                '8 Failed Jobs' => 'Failed jobs, tag search, retry history',
            ],
            'NAVIGATION' => [
                'Tab/Shift+Tab' => 'Cycle pages',
                '←/→' => 'Cycle pages, or switch Metrics Jobs/Queues',
                '1-8' => 'Jump to a page',
                '/ or Esc' => 'Local filter; server search on Batches/Failed',
                ':' => 'Command prompt (dashboard, metrics queues, ...)',
                'r' => 'Refresh data',
                '?' => 'Toggle help',
                'q / Ctrl+C' => 'Quit',
            ],
            'ACTIONS' => [
                'Enter' => 'Open detail preview',
                '[ / ]' => 'Previous/next page (jobs, batches, tag detail)',
                'a' => 'Monitor a tag (Monitoring)',
                'x' => 'Stop monitoring selected tag (confirm)',
                'R' => 'Retry failed job or batch failed jobs (confirm)',
                'd' => 'Forget failed job (confirm)',
                'b' => 'Open batch from failed job preview',
                'o' => 'Open original failed job from retry preview',
                'y / n' => 'Confirm or cancel action',
            ],
            'MONITORING DETAIL' => [
                '←/→' => 'Switch Recent Jobs / Failed Jobs tab',
                '[ / ]' => 'Paginate tag jobs',
                'Enter' => 'Open selected tag job detail',
            ],
            'BATCH DETAIL' => [
                'j/k' => 'Select failed job',
                'Enter' => 'Open selected failed job detail',
                'R' => 'Retry all failed jobs in batch (confirm)',
            ],
            'FAILED JOB PREVIEW' => [
                'R / d' => 'Retry or forget failed job',
                'b / o' => 'Follow batch or original failed job',
                'Esc' => 'Back to previous screen',
            ],
            'COMMANDS' => [
                'dashboard | overview | home' => 'Open Dashboard',
                'monitoring | tags' => 'Open Monitoring',
                'metrics [jobs|queues]' => 'Open Metrics type',
                'batches | pending | completed | silenced | failed' => 'Open module',
                'jobs pending|completed|silenced|failed' => 'Open job list',
                'refresh | help | quit' => 'Global commands',
            ],
        ];

        $lines = [];

        foreach ($entries as $title => $rows) {
            if ($lines !== []) {
                $lines[] = '';
            }

            $lines[] = Theme::section($title);

            foreach ($rows as $key => $description) {
                $keyText = Format::pad((string) $key, 38);
                $lines[] = '  '.Theme::accent($keyText).' '.Theme::muted((string) $description);
            }
        }

        return $lines;
    }

    /**
     * @param  list<array{label: string, width?: int}>  $columns
     * @return list<int>
     */
    private function resolveWidths(array $columns, int $width): array
    {
        $count = count($columns);

        if ($count === 0) {
            return [];
        }

        $available = max($count, $width - $count);
        $widths = array_fill(0, $count, 0);
        $fixedSum = 0;
        $flex = [];

        foreach ($columns as $index => $column) {
            if (isset($column['width']) && $column['width'] > 0) {
                $widths[$index] = $column['width'];
                $fixedSum += $column['width'];
            } else {
                $flex[] = $index;
            }
        }

        if ($fixedSum > $available) {
            $scale = $available / $fixedSum;

            foreach ($widths as $index => $value) {
                if ($value > 0) {
                    $widths[$index] = max(4, (int) floor($value * $scale));
                }
            }

            $fixedSum = array_sum($widths);
        }

        if ($flex !== []) {
            $remaining = max(count($flex) * 4, $available - $fixedSum);
            $share = intdiv($remaining, count($flex));
            $extra = $remaining - ($share * count($flex));

            foreach ($flex as $index) {
                $widths[$index] = max(4, $share + ($extra > 0 ? 1 : 0));

                if ($extra > 0) {
                    $extra--;
                }
            }
        }

        return array_values($widths);
    }

    /**
     * @param  list<array{label: string, width?: int}>  $columns
     * @param  list<int>  $widths
     */
    private function headerLine(array $columns, array $widths): string
    {
        $line = '';

        foreach ($columns as $index => $column) {
            $line .= ' '.Theme::tableHeader(Format::pad($column['label'], $widths[$index] ?? 4));
        }

        return $line;
    }

    /**
     * @param  list<string>  $cells
     * @param  list<int|null>  $colors
     * @param  list<int>  $widths
     */
    private function formatRow(array $cells, array $colors, array $widths, int $width, bool $selected): string
    {
        if ($selected) {
            $plain = '';

            foreach ($widths as $index => $cellWidth) {
                $plain .= ' '.Format::pad(Value::string($cells[$index] ?? ''), $cellWidth);
            }

            return Theme::selectedRow($plain, $width);
        }

        $line = '';

        foreach ($widths as $index => $cellWidth) {
            $text = Format::pad(Value::string($cells[$index] ?? ''), $cellWidth);
            $color = $colors[$index] ?? null;
            $line .= ' '.($color !== null ? Ansi::style($text, foreground: $color) : $text);
        }

        return $line;
    }

    private static function floatOrNull(mixed $value): ?float
    {
        if ($value === null || $value === '') {
            return null;
        }

        return Value::float($value);
    }
}
