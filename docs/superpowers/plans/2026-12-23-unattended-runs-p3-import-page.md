# P3 Import Page Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Turn each CSV import's View page into its one home page, with status, place in line, runner health, a search meter, an activity log and the Pause / Resume / Cancel / Retry failed buttons. Also add Status, Search % and Download columns to the Imports list, and a panel-wide "background runner stopped" banner.

**Architecture:** A read-only service (`ImportProgress`) turns an import into one immutable data object. The page renders that object through a Filament schema `View` component and re-polls every 5 s. Buttons call P1's `ImportLifecycle` and nothing else. The banner is a `BODY_START` render hook that reads P1's `RunnerHealth`. No new tables.

**Tech Stack:** Laravel 13, Filament 5 (Livewire 4), PHPUnit 12, run inside the `cars-ci-php:8.3` container.

**Spec:** `docs/superpowers/specs/2026-12-23-unattended-runs-and-browser-downloads-design.md` (§6.4 is this phase). **Contract:** `docs/superpowers/plans/2026-12-23-unattended-runs-00-contract.md`. Read both before starting. Use contract names exactly.

## Before you start

- **P1 must be merged.** It provides `DisplayTime` (with the `cars-images.display_timezone` setting), `ImportStatus`, `ImportEvent`, `ImportActivity`, `RunnerState`, `RunnerHealth`, `ImportLifecycle` and `ImportCancelledException`, and the `status`, `started_at` and `finished_at` columns on `csv_imports`. Check with `git log origin/main --oneline | head` and look for the P1 merge.
- Branch: `git fetch origin && git switch -c feat/p3-import-page origin/main`.
- Tests: `docker run --rm -u "$(id -u):$(id -g)" -v "$PWD":/app -w /app cars-ci-php:8.3 php artisan test` (add `--filter=Name`). If `docker info` fails, run `systemctl --user start docker-desktop` first. Pint runs in the same container: `vendor/bin/pint --test`.
- Record the baseline count before changing anything. Every task ends with the whole suite green.
- P4 runs in parallel and also edits `app/Providers/Filament/AdminPanelProvider.php`. If it merges first, rebase and keep both render hooks.

## Global Constraints

- **Panel styling:** the panel loads only Filament's precompiled CSS, with no app Tailwind build. Use Filament Blade components (`x-filament::section`, `x-filament::badge`, `x-filament::callout`, `x-filament::link`, `x-filament::button`) and inline `style=""` with the palette's custom properties: `var(--primary-600)`, `var(--danger-600)`, `var(--success-600)`, `var(--gray-500)`. Utility classes such as `flex` or `p-4` do nothing here. Copy the progress-bar markup pattern from `resources/views/filament/pages/results-coverage.blade.php`.
- **Filter links:** Filament 5 reads table filters from the `filters` query key. The old `tableFilters` key silently shows the unfiltered list.
- **Numbers** use thousands separators: `number_format($n)` gives `23,994`.
- **Times:** shown in `config('cars-images.display_timezone')`, formatted by P1's `DisplayTime`. Show `H:i` when the moment falls today in that zone, otherwise `M j H:i`.
- **Polling:** the home page refreshes every 5 s (`wire:poll.5s`) and reloads the record on each render.
- **Exact copy:** the strings in the Copy table below are fixed. Tests assert them.
- **Contract names** are used exactly. P1's types are consumed, never redefined.
- **No schema changes** in P3.

### Copy (exact strings)

| Where | Text |
|---|---|
| Header line | `Uploaded by {name} · {time} · {total_rows} rows → {unique_combos} queries` |
| Status, queued | `Queued ({ordinal} in line)` |
| Status, running | `Running ({ordinal} in line)` |
| Status, paused | `Paused` |
| Status, cancelled | `Cancelled` |
| Status, finished | `Finished {time} · took {duration}`, plus ` · ✉ {notified message}` when the latest `notified` event exists |
| Runner, healthy | `Background runner: last ran {ago} ago ✓` |
| Runner, stalled | `Background runner: last ran {ago} ago, not running` |
| Runner, never ran | `Background runner: has not run yet` |
| Meter, main | `{done} / {total} ({percent}%)` |
| Meter, time left | ` · about {n} h left` (≥ 60 min, rounded to the nearest hour) · ` · about {n} min left` (1–59 min) · ` · less than a minute left` · ` · estimating time left…` (active and ETA null) · nothing (not active) |
| Meter, breakdown | `{withImages} with images ({imageCount} images) · {noImages} no images · {failed} failed` |
| Meter, cancelled suffix | ` · {waiting} not run (cancelled)` |
| Blocked line | `Paused: Wikimedia asked us to slow down, retrying at {H:i}` |
| Activity heading | `Activity` |
| Activity overflow | `Showing the latest 100 of {n} events` |
| Banner, has run | `Background runner hasn't run since {time}. Check the SiteGround cron job.` |
| Banner, never ran | `Background runner hasn't run yet. Check the SiteGround cron job.` |
| Cancel modal | heading `Cancel this import?` · description `{waiting} queries that have not run will be skipped. Results found so far stay available.` · confirm `Cancel import` |
| Toasts | `Import paused` · `Import resumed` · `Import cancelled` · `{n} failed queries queued again` · on `ImportCancelledException`: `This import was cancelled, so it can't be retried.` |
| Retry button | `Retry failed ({failed})` |

Formats:
- `{ago}`: `{n} s` (< 60 s), `{n} min` (< 60 min), `{n} h` (< 48 h), `{n} d`.
- `{duration}`: `under a minute`, `{m} min`, `{h} h {m} min`.
- `{ordinal}`: `1st 2nd 3rd 4th … 11th 12th 13th … 21st 22nd 23rd … 101st 111th 112th`.

## Review Focus

1. **An import with zero queries** (`unique_combos = 0`, no `car_searches`). It must render `0 / 0 (0%)` with no division by zero and no time-left text, and the Imports list shows `0%`. → test in Task 2 and Task 4.
2. **Just started, or just back from a long block:** active, but no query completed in the last 30 minutes. It must say `estimating time left…`, never `0 s` or a huge number. → test in Task 2.
3. **Places in line past 3rd** (11th, 12th, 13th, 21st, 22nd). The ordinal must be correct. A reasonable person reads "11st in line" as broken. → test in Task 4.
4. **The cron deliberately removed with nothing waiting** (an old heartbeat, zero pending queries). There must be **no** banner, because nothing is stuck. A guest on the login page must never see it either. → test in Task 3.
5. **The record changes while the page is open** (the runner finishes the import, or another user cancels it). The next 5 s poll must show the new status and buttons, not the stale ones. → test in Task 4 (status changed in the DB between two renders).

---

### Task 1: One builder for Search Queries deep links (and fix the stale link)

**Files:**
- Create: `app/Filament/Support/SearchQueriesUrl.php`
- Modify: `app/Filament/Pages/Results.php` (its private `searchQueriesUrl()` delegates to the new class); `app/Filament/Resources/CsvImportResource/Pages/ViewCsvImport.php` (the "Go to Search Queries" action, which today uses the dead `tableFilters` key)
- Test: `tests/Feature/Filament/SearchQueriesUrlTest.php`

**Interfaces:**
- Produces: `SearchQueriesUrl::make(?int $importId, array $filters = []): string`, where `$filters` is a map of filter name to value. For example `['coverage' => 'with_images']` or `['status' => 'failed']` gives `route('filament.admin.resources.search-queries.index', ['filters' => [name => ['value' => (string) value], 'csv_import_id' => ['value' => (string) $importId]]])`.

- [ ] **Step 1: Write the failing tests.**

```php
public function test_link_uses_the_filters_key_filament_5_reads(): void
{
    $url = SearchQueriesUrl::make(7, ['coverage' => 'with_images']);
    $this->assertStringContainsString(urlencode('filters[coverage][value]').'=with_images', $url);
    $this->assertStringContainsString(urlencode('filters[csv_import_id][value]').'=7', $url);
    $this->assertStringNotContainsString('tableFilters', $url);
}
public function test_failed_link_targets_the_status_filter(): void   // ['status' => 'failed'] → filters[status][value]=failed
public function test_filtered_list_shows_only_that_imports_failed_rows(): void
// two imports, failed + completed rows in each; Livewire::test(ListSearchQueries::class) with
// ->set('tableFilters', …) is NOT what a link does — instead GET the URL as the user and
// assertSee the failed row's model of import A, assertDontSee import B's and the completed row's.
public function test_go_to_search_queries_action_is_filtered(): void
// Livewire::test(ViewCsvImport::class, ['record' => $import->getRouteKey()])
//   ->assertActionHasUrl('goToQueries', SearchQueriesUrl::make($import->id));
```

- [ ] **Step 2: Run** `--filter=SearchQueriesUrlTest`. Expected: FAIL.
- [ ] **Step 3: Implement** the class. Point `Results::searchQueriesUrl()` and the `goToQueries` action at it.
- [ ] **Step 4: Run** this test and `--filter=RunCoverageTest` (it already pins the Results links). Expected: PASS. Full suite: green.
- [ ] **Step 5: Commit** `fix(p3): build Search Queries deep links in one place with the filters key`.

### Task 2: `ImportProgress` — the numbers behind the meter

**Files:**
- Create: `app/Services/Imports/ImportProgress.php`, `app/Services/Imports/ImportProgressData.php`
- Test: `tests/Feature/Services/Imports/ImportProgressTest.php`

**Interfaces:**
- Consumes: `ImportCoverage::for(?int $importId): ?array` (existing), and `ImportStatus::isActive()` (P1).
- Produces (contract): `ImportProgress::for(CsvImport $import): ImportProgressData`, a readonly class with these public properties:
  - `int $total`, `int $done`, `int $withImages`, `int $noImages`, `int $failed`, `int $waiting`, `int $percent`
  - `?int $etaSeconds`
  - `int $imageCount`, `int $rejectedImageCount`

**Definitions:**
- `total`, `withImages`, `noImages`, `failed` come straight from `ImportCoverage::for($import->id)`.
- `waiting = not_run` (pending + running) and `done = searched` (`total − waiting`). When coverage is `null` (no queries), every count is 0.
- `percent = total > 0 ? (int) floor(100 * done / total) : 0`. Use floor, so the meter never shows 100% while one query is left.
- `etaSeconds` is `null` unless `$import->status->isActive()` and `waiting > 0`. In that case, take this import's queries with status `completed` or `failed` and `updated_at >= now − 30 min`, and call their count `n`:
  - if `n = 0`, it is `null`
  - otherwise `window = max(60, now − min(updated_at))` in seconds, and `etaSeconds = (int) ceil(waiting * window / n)`
- `imageCount` counts every `car_images` row of the import's searches. `rejectedImageCount` counts those with `review_status = 'rejected'`.

- [ ] **Step 1: Write the failing tests.** Build fixtures with `CsvImport::create([...])` and `CarSearch::create([...])` as in `tests/Feature/Filament/RunCoverageTest.php`. Use `Carbon::setTestNow()` for time.

```php
public function test_counts_match_import_coverage(): void
{   // mixed fixture: 2 completed with images, 1 completed empty, 1 failed, 2 pending, 1 running
    $data = app(ImportProgress::class)->for($import);
    $coverage = app(ImportCoverage::class)->for($import->id);
    $this->assertSame($coverage['total'], $data->total);
    $this->assertSame($coverage['searched'], $data->done);
    $this->assertSame($coverage['not_run'], $data->waiting);
    $this->assertSame([$coverage['with_images'], $coverage['no_images'], $coverage['failed']],
                      [$data->withImages, $data->noImages, $data->failed]);
    $this->assertSame(57, $data->percent);              // floor(100*4/7)
}
public function test_import_with_no_queries_is_all_zero(): void            // Review Focus 1: total 0, percent 0, eta null
public function test_eta_is_null_without_recent_completions(): void         // Review Focus 2: running, 10 waiting, last completion 45 min ago
public function test_eta_from_recent_rate(): void
// running; 12 completed with updated_at spread over the last 20 min (earliest 20 min ago); 30 waiting
// → window 1200 s, n 12 → eta = ceil(30*1200/12) = 3000
public function test_eta_is_null_when_not_active(): void                    // paused / finished / cancelled with waiting > 0
public function test_image_counts_include_rejected_separately(): void       // 5 images, 2 rejected → imageCount 5, rejected 2
```

- [ ] **Step 2: Run** `--filter=ImportProgressTest`. Expected: FAIL.
- [ ] **Step 3: Implement** both classes. Keep ETA in a private method. Count images with one query joined through `car_searches.csv_import_id`, plus one filtered count; do not iterate in PHP.
- [ ] **Step 4: Run.** Expected: PASS. Full suite: green.
- [ ] **Step 5: Commit** `feat(p3): compute an import's search progress and time left`.

### Task 3: Panel-wide runner banner

**Files:**
- Create: `resources/views/filament/runner-banner.blade.php`
- Modify: `app/Providers/Filament/AdminPanelProvider.php` (add a `->renderHook(PanelsRenderHook::BODY_START, …)`; keep the existing `BODY_END` hook untouched)
- Test: `tests/Feature/Filament/RunnerBannerTest.php`

**Interfaces:**
- Consumes: `RunnerHealth::isStalled()` and `RunnerHealth::lastRanAt()` (P1); `RunnerState::current()` (P1, tests only); `DisplayTime::moment()` (P1).
- Produces: the hook closure `fn (): View|string => auth()->check() && app(RunnerHealth::class)->isStalled() ? view('filament.runner-banner', ['lastRanAt' => …]) : ''`.

The view is one `x-filament::callout`, colour `danger`, icon `heroicon-o-exclamation-triangle`, using the banner copy.

- [ ] **Step 1: Write the failing tests.** Use HTTP feature tests as an authenticated user: `$this->actingAs($user)->get(CsvImportResource::getUrl('index'))`.

```php
public function test_banner_shows_when_queries_wait_and_heartbeat_is_old(): void
{   // queued import with 1 pending query; RunnerState::current()->update(['last_ran_at' => now()->subMinutes(11)])
    ->assertSee("Background runner hasn't run since", false)->assertSee('Check the SiteGround cron job.');
}
public function test_banner_shows_never_ran_copy_when_no_heartbeat(): void
public function test_no_banner_when_heartbeat_is_fresh(): void              // last_ran_at 2 min ago
public function test_no_banner_when_nothing_waits_even_if_heartbeat_old(): void  // Review Focus 4
public function test_guest_login_page_never_shows_banner(): void           // stalled state; get('/admin/login') → assertDontSee
```

- [ ] **Step 2: Run** `--filter=RunnerBannerTest`. Expected: FAIL.
- [ ] **Step 3: Implement** the view and the hook.
- [ ] **Step 4: Run.** Expected: PASS. Full suite: green.
- [ ] **Step 5: Commit** `feat(p3): warn on every panel page when the background runner has stopped`.

### Task 4: The import home page

**Files:**
- Modify: `app/Filament/Resources/CsvImportResource/Pages/ViewCsvImport.php`
- Create:
  - `resources/views/filament/import/home.blade.php` (root `<div wire:poll.5s>`)
  - `resources/views/filament/import/search-meter.blade.php`
  - `resources/views/filament/import/activity.blade.php`
- Test: `tests/Feature/Filament/ImportHomePageTest.php`

**Interfaces:**
- Consumes:
  - `ImportProgress::for()` (Task 2), `SearchQueriesUrl::make()` (Task 1)
  - from P1: `DisplayTime` (`moment()`, `ago()`, `duration()` and `ordinal()`), `ImportStatus` (`label()`, `isActive()`), `ImportLifecycle::queuePosition()`, `RunnerHealth::lastRanAt()`, `isStalled()`, `isBlocked()` and `blockedUntil()`, `CsvImport::events()`, `ImportEvent::TYPE_NOTIFIED`
- Produces:
  - `ViewCsvImport::homeData(): array`, public so tests can inspect it. Keys: `import`, `progress`, `statusText`, `runnerText`, `runnerHealthy` (bool), `blockedText` (?string), `meterText`, `etaText`, `breakdownText`, `links` (`with_images`, `no_images` and `failed` URLs), `events` (latest 100, ascending), `eventTotal`.
  - The view slot `@includeIf('filament.import.download-section', ['import' => $record])`, placed between the search meter and the activity log. **P5 fills this slot.**

Structure of `infolist()`: return a single `Filament\Schemas\Components\View::make('filament.import.home')->viewData(fn (): array => $this->homeData())`. `homeData()` calls `$this->record->refresh()` first, so each poll reads fresh state.

Layout, top to bottom:
1. The header line.
2. A status badge (`x-filament::badge`: queued gray, running warning, paused gray, cancelled danger, finished success) with the runner line on the same row.
3. A `x-filament::section` headed `Search`, holding the meter text, a progress bar (danger colour while `blockedText` is set), the blocked line, and the breakdown. The three counts in the breakdown are `x-filament::link`s to `links[...]`.
4. The download slot.
5. A `x-filament::section` headed `Activity`, with one row per event, `DisplayTime::moment($event->occurred_at)` then the message, plus the overflow line when `eventTotal > 100`.

- [ ] **Step 1: Write the failing tests.** Use `Livewire::actingAs($user)->test(ViewCsvImport::class, ['record' => $import->getRouteKey()])`. Fixtures set `status` with the P1 cast. Set `RunnerState::current()` to fresh `last_ran_at` unless a test says otherwise.

```php
public function test_running_import_shows_place_meter_and_breakdown(): void
{   // 2nd import by id; 23,994-style numbers aren't needed — use 7 queries as in Task 2
    ->assertSee('Running (1st in line)')->assertSee('4 / 7 (57%)')
    ->assertSee('with images')->assertSee('no images')->assertSee('failed');
}
public function test_each_status_renders_its_label(): void
// data provider: queued→'Queued (2nd in line)', paused→'Paused', cancelled→'Cancelled' + 'not run (cancelled)',
// finished (started_at 10:00, finished_at 29:38 later)→'took 19 h 38 min'
public function test_ordinals_past_third(): void                    // Review Focus 3: 11 queued imports ahead → 'Queued (12th in line)'
public function test_blocked_line_while_wikimedia_blocks(): void   // RunnerState blocked_until = 14:29 → 'retrying at 14:29'
public function test_estimating_when_no_recent_rate(): void         // → 'estimating time left…'
public function test_zero_query_import_renders(): void              // Review Focus 1 → '0 / 0 (0%)'
public function test_breakdown_links_are_filtered(): void
{   $data = $component->instance()->homeData();
    $this->assertSame(SearchQueriesUrl::make($import->id, ['status' => 'failed']), $data['links']['failed']);
    // and with_images / no_images via coverage
}
public function test_activity_in_time_order(): void
// record 3 events via ImportActivity::record with occurred_at out of insertion order → assertSeeInOrder
public function test_finished_shows_emailed_when_notified_event_exists(): void   // '✉ Emailed Rob'
public function test_poll_picks_up_status_change(): void            // Review Focus 5:
// render running → $import->forceFill(['status' => ImportStatus::Cancelled])->save() → $component->call('$refresh')
// → assertSee('Cancelled')->assertDontSee('Running (')
public function test_download_slot_is_included_when_view_exists(): void
// View::addLocation(<tmp dir with filament/import/download-section.blade.php echoing 'SLOT-OK'>) → assertSee('SLOT-OK')
```

- [ ] **Step 2: Run** `--filter=ImportHomePageTest`. Expected: FAIL.
- [ ] **Step 3: Implement** `homeData()` and the three views, using the Copy table and Global Constraints.
- [ ] **Step 4: Run.** Expected: PASS. Full suite: green.
- [ ] **Step 5: Commit** `feat(p3): make the import view page its home, with meter and activity`.

### Task 5: Header buttons — Pause, Resume, Cancel, Retry failed

**Files:**
- Modify: `app/Filament/Resources/CsvImportResource/Pages/ViewCsvImport.php` (`getHeaderActions()`; keep `goToQueries` from Task 1)
- Test: `tests/Feature/Filament/ImportHomeActionsTest.php`

**Interfaces:**
- Consumes: `ImportLifecycle::pause|resume|cancel(CsvImport, User): void`, `ImportLifecycle::retryFailed(CsvImport, User): int`, `ImportCancelledException` (P1), and `ImportProgress::for()` (for the counts in labels and the modal).

Action names and visibility:

| Action | Visible when |
|---|---|
| `pause` | queued or running |
| `resume` | paused |
| `cancel` | queued, running or paused. `requiresConfirmation()` with the Cancel modal copy |
| `retryFailed` | `failed > 0` and status is not cancelled. Label `Retry failed ({failed})` |

Each action calls the lifecycle with `auth()->user()`, sends its toast, then `$this->record->refresh()`.

- [ ] **Step 1: Write the failing tests.**

```php
public function test_visibility_per_status(): void
// data provider over the five statuses → assertActionVisible / assertActionHidden for the four names
public function test_pause_calls_the_lifecycle(): void
{   $this->mock(ImportLifecycle::class, fn ($m) => $m->shouldReceive('pause')->once()
        ->withArgs(fn ($i, $u) => $i->is($import) && $u->is($user)));
    $component->callAction('pause')->assertNotified('Import paused');
}
// same shape for resume, cancel (callAction('cancel') confirms), retryFailed (andReturn(3) → '3 failed queries queued again')
public function test_retry_on_cancelled_import_shows_error_toast(): void
// mock retryFailed to throw ImportCancelledException → assertNotified("This import was cancelled, so it can't be retried.")
public function test_cancel_modal_states_how_many_are_skipped(): void
// 5 pending → mountAction('cancel')->assertActionMounted('cancel') and assertSee('5 queries that have not run will be skipped.')
```

- [ ] **Step 2: Run** `--filter=ImportHomeActionsTest`. Expected: FAIL.
- [ ] **Step 3: Implement** the four actions.
- [ ] **Step 4: Run.** Expected: PASS. Full suite: green.
- [ ] **Step 5: Commit** `feat(p3): pause, resume, cancel and retry an import from its page`.

### Task 6: Imports list columns and the Download seam for P5

**Files:**
- Modify: `app/Filament/Resources/CsvImportResource.php` (`table()`)
- Create: `app/Services/Downloads/DownloadStatusLabel.php`
- Test: `tests/Feature/Filament/CsvImportResourceTest.php` (extend it)

**Interfaces:**
- Consumes: `ImportStatus::label()`, `ImportLifecycle::queuePosition()` and `DisplayTime::ordinal()` (P1).
- Produces: `DownloadStatusLabel::for(CsvImport $import): string`, which returns `'–'` in P3. **P5 replaces the body** to return `part {n}/{m}`, `Done ✓` or `–`. Reported as a contract addition.

New columns, placed after `File`:

| Column | Content |
|---|---|
| `status` | badge `{label}`, plus ` ({ordinal})` when `queuePosition()` is not null; same colours as Task 4 |
| `search_percent` | label `Search`, `{percent}%` |
| `download` | label `Download`, `DownloadStatusLabel::for($record)` |

Compute the percent from `modifyQueryUsing` with `withCount(['searches as searches_total', 'searches as searches_waiting' => fn ($q) => $q->whereIn('status', ['pending', 'running'])])`, giving `floor(100 * (total − waiting) / total)` and `0` when the total is 0. Do not call `ImportProgress` per row.

- [ ] **Step 1: Write the failing tests.**

```php
public function test_list_shows_status_with_place_in_line(): void   // two queued → 'Queued (1st)', 'Queued (2nd)'
public function test_list_shows_search_percent(): void              // 4 of 7 searched → '57%'; zero-query import → '0%'
public function test_list_download_column_is_a_dash_until_p5(): void // assertTableColumnStateSet('download', '–', $import)
```

- [ ] **Step 2: Run** `--filter=CsvImportResourceTest`. Expected: FAIL.
- [ ] **Step 3: Implement** the columns and `DownloadStatusLabel`.
- [ ] **Step 4: Run.** Expected: PASS. Full suite: green.
- [ ] **Step 5: Commit** `feat(p3): show status, search progress and download state on the Imports list`.

### Task 7: Finish the branch

- [ ] **Step 1: Run the full suite and Pint** in the container. Expected: all green (baseline + the new tests), and `pint --test` clean.
- [ ] **Step 2: Manual look (optional, local Docker stack).** Open an import's page with one queued and one running import, and check the layout reads like the spec's §6.4 sketch in light and dark mode.
- [ ] **Step 3: Push and open a PR** titled `P3: import home page, Imports list columns and runner banner`. The body lists the Copy table. End it with the repo's standard PR footer.
- [ ] **Step 4: Server steps after merge:** none.

---

## Self-review notes

- **Spec coverage, §6.4:**
  - header: Task 4
  - status and place in line: Tasks 4 and 6
  - runner line: Task 4
  - meter, links and blocked line: Tasks 2 and 4
  - activity log: Task 4
  - buttons: Task 5
  - list columns: Task 6
  - banner: Task 3
  - polling: Task 4
  - download slot: Task 4
- **Not P3** (handled elsewhere): Search Queries' display-only callout (P1), notifications (P4), the Download section content (P5).
- **Contract names used:**
  - `ImportProgress::for` and the `ImportProgressData` properties exactly
  - `RunnerHealth`, `ImportLifecycle`, `ImportStatus`, `ImportEvent::TYPE_NOTIFIED`, `CsvImport::events()`
  - the `filament.runner-banner` view and `BODY_START` hook
  - the `filament.import.download-section` slot
- **Additions this plan introduces** (to be added to the contract in this PR): `SearchQueriesUrl::make` and `DownloadStatusLabel::for`. `DisplayTime` is P1's.
