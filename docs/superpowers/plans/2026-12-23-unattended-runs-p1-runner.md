# P1 Background Runner Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** CSV queries run unattended from a SiteGround cron job, one import at a time, oldest first. Imports gain a lifecycle (queued / running / paused / cancelled / finished) and an activity log, and nothing in the panel or the phone app drives runs any more.

**Architecture:** Every minute, `cars:run-pending` takes a cache lock and claims `pending` query rows one by one with a conditional update. Each query runs through the existing `RunSearchQueryAction`, or reuses an earlier import's completed result. The command writes a heartbeat, pauses itself on Wikimedia blocks, and finishes imports as they drain. The panel's Run buttons, the API's `run-chunk` and the phone app now only *queue* work.

**Tech Stack:** Laravel 13, Filament 5 (Livewire 4), PHPUnit 12 on SQLite in Docker, Expo 57 / React Query / Zod / Jest for the phone app.

**Spec:** [`docs/superpowers/specs/2026-12-23-unattended-runs-and-browser-downloads-design.md`](../specs/2026-12-23-unattended-runs-and-browser-downloads-design.md), sections §6.1, §6.2, §6.9 (steps 1 and 1a), §6.10, §7 (P1 row) and §12.
**Contract:** [`2026-12-23-unattended-runs-00-contract.md`](2026-12-23-unattended-runs-00-contract.md). Every public name below comes from it.

## Before you start

1. **Prerequisites:**
   - PR #4 (the composer security update) is merged. Without it, CI's `composer audit` fails on `main`.
   - The docs PR that carries the spec, the contract and this plan is merged.
2. **Branch:** `git switch -c feat/p1-background-runner origin/main`.
3. **PHP tests run in Docker.** Host PHP has no `pdo_sqlite`. If `docker info` fails, start Docker Desktop first: `systemctl --user start docker-desktop`.
   ```bash
   docker run --rm -u "$(id -u):$(id -g)" -v "$PWD":/app -w /app cars-ci-php:8.3 php artisan test
   ```
   Add `--filter=ClassName` to run a subset. The baseline is 363 passing.
   Pint runs in the same container: `vendor/bin/pint --test`.
4. **Phone app:** `cd mobile && npx jest && npm run typecheck && npm run lint` on the host. The baseline is 182 Jest tests passing.
5. **Read before Task 2:** spec §6.1–§6.2, and the contract's Data, PHP types, Config, API and Activity messages sections.
6. **Server steps:** this plan ends with server steps (see "Server steps" below). **Steps S1–S3 must be done before the PR is merged**, because merging deploys to production, and from that deploy on only the cron job runs CSV queries.

## Global Constraints

- **Names:** use the contract's names exactly. Search statuses stay `pending | running | completed | failed`; no new value may appear (the phone app's `SearchStatusSchema` is a strict enum).
- **Dependencies:** no new Composer or npm dependencies.
- **Pacing:** serial only, with `bulk_run_sleep_seconds_between_queries` (1 s) between queries. Never two queries toward Wikimedia at once.
- **The runner's lock:** name `'cars-runner'`, taken non-blocking. It expires after `runner_max_seconds + runner_lock_extra_seconds` (50 + 300 by default). Never use the scheduler's `withoutOverlapping()`, whose default lock lasts 24 hours.
- **Claims:** only `pending` is claimed. `failed` is never retried automatically.
- **Blocks:** a block puts the interrupted query back to `pending`.
- **Defaults:**

  | Setting | Default |
  |---|---|
  | `runner_max_seconds` | 50 |
  | `runner_lock_extra_seconds` | 300 |
  | `runner_stale_claim_minutes` | 5 |
  | `runner_stale_minutes` | 10 |
  | `reuse_days` | 30 |
  | `block_default_minutes` | 15 |
  | `block_alert_hours` | 3 |
  | `display_timezone` | UTC |

- **Activity messages:** exact copy from the contract's "Activity messages" table.
  - A time inside a message is formatted `H:i` in `display_timezone` (Task 1). The app itself stays in UTC.
  - **Any event that names a time also stores it machine-readably in `details`.** The `blocked` event stores `details['retry_at']` (ISO-8601, UTC). Pages format it with `DisplayTime::moment()` instead of parsing the message.
- **Displayed times:** every time a person reads (the panel callout, activity messages) goes through `App\Support\DisplayTime` (Task 1) or `display_timezone`. Never call `diffForHumans()` or a bare `format()` on a time that is shown.
- **The block fields have one writer:** P1 alone writes `runner_states.blocked_since`, `blocked_until` and `block_alert_sent_at` (Task 7). P4 listens to `WikimediaBlockPersisting` and only reads them. P1 creates `stall_alert_sent_at` but never writes it; only P4 does.
- **Panel styling:** Filament components and inline styles only. No Tailwind utility classes; the panel loads only Filament's precompiled CSS.
- **Merging is deploying:** merging to `main` deploys to SiteGround and publishes the mobile web build.

## Review Focus

1. **A runner killed mid-query** (SiteGround ends the process). The query stays `running` and the lock stays held. *Expected:* the lock expires after budget + extra seconds, and the next run returns the query to `pending` once it is older than `runner_stale_claim_minutes`. Tests in Task 7: `test_a_dead_runners_lock_expires` and `test_stale_claims_return_to_pending`.
2. **An import with nothing claimable but not finished**, for example its last query was claimed by a dead runner that isn't stale yet. *Expected:* the runner skips it for this invocation and doesn't spin. Test in Task 7: `test_an_import_with_only_in_flight_queries_is_skipped_not_spun`.
3. **An import that can never have work:** zero searches, or every search `failed`. *Expected:* it becomes `finished` on the next run instead of holding the front of the line forever. Test in Task 7: `test_an_import_with_nothing_pending_finishes_and_frees_the_line`.
4. **A re-upload while the first import is still running.** *Expected:* each query the first import has completed is reused even though that import isn't finished. Queries the first import hasn't reached yet run normally. Test in Task 6: `test_it_reuses_a_result_from_an_import_that_is_still_running`.
5. **Resuming an old paused import** (every import with waiting rows is paused by the migration), from the panel's Run actions or the phone. *Expected:* the import goes back to `queued`, keeps its place by id, and records "Resumed by {name}". Tests in Task 9: `test_run_selected_resumes_a_paused_import`, and in Task 10: `test_it_resumes_a_paused_import`.
6. **One writer for the block fields.** A second block inside one episode must not move `blocked_since`, or the 3-hour alert would never fire. A reused result makes no request to Wikimedia, so it must not end an episode. *Expected:* Task 7's tests `test_a_second_block_keeps_the_episode_start`, `test_a_reused_result_does_not_end_the_block_episode` and `test_the_first_success_after_a_block_ends_the_episode`.

---

### Task 1: Display times

**Files:**
- Create: `app/Support/DisplayTime.php`
- Modify: `config/cars-images.php` (add `'display_timezone' => env('CARS_DISPLAY_TIMEZONE', 'UTC')`, with a one-line comment: the zone people read times in; the app itself stays in UTC), `.env.example` (add `CARS_DISPLAY_TIMEZONE=UTC`)
- Test: `tests/Feature/Support/DisplayTimeTest.php`. It extends `Tests\TestCase` because it reads config; tests in `tests/Unit` here extend plain PHPUnit, with no app booted.

**Interfaces:**
- **Produces** (contract): `App\Support\DisplayTime::moment(?CarbonInterface $at): string`, `ago(?CarbonInterface $at): string`, `duration(int $seconds): string` and `ordinal(int $n): string`, all static. P3, P4 and P5 consume it, so it ships with P1 before they branch.
- **Rules:**
  - `moment()`: `$at->copy()->setTimezone(config('cars-images.display_timezone'))->format('M j H:i')`, for example `Dec 23 13:02` or `Dec 3 09:05`. It never changes the time it was given. Null returns `–` (an en dash, as in P3's `DownloadStatusLabel`).
  - `duration()`: negative counts as 0, and every unit rounds down.
    - under 60 → `{s} s`
    - under 3 600 → `{m} min` (seconds dropped)
    - under 86 400 → `{h} h {m} min`, or `{h} h` when m is 0
    - from 86 400 → `{d} d {h} h`, or `{d} d` when h is 0
  - `ago()`: null returns `never`. Otherwise `duration(whole seconds from $at to now) . ' ago'`, where a time in the future counts as 0 (`0 s ago`).
  - `ordinal()`: English suffixes `st`, `nd`, `rd`, `th`. Anything ending in 11, 12 or 13 takes `th`. Plain arithmetic, no `NumberFormatter`, so it doesn't depend on the `intl` extension.
  - **Null outputs:** the contract doesn't fix what `moment(null)` and `ago(null)` return. These are P1's choice, and later phases rely on them.

- [ ] **Step 1: Write the failing tests** (`DisplayTimeTest`)
  - `test_moment_uses_the_display_timezone`: `display_timezone` `Asia/Manila` → `moment(CarbonImmutable::parse('2026-12-23 05:02:00', 'UTC')) === 'Dec 23 13:02'`.
  - `test_moment_defaults_to_utc`: `2026-12-03 09:05:40` UTC → `'Dec 3 09:05'`.
  - `test_moment_does_not_change_the_time_it_was_given`: a mutable `Carbon` in UTC still has `tzName === 'UTC'` after the call.
  - `test_moment_of_nothing_is_a_dash`: `moment(null) === '–'`.
  - `test_duration` (data provider):
    | Seconds | Result |
    |---|---|
    | 0 | `0 s` |
    | 40 | `40 s` |
    | 60 | `1 min` |
    | 119 | `1 min` |
    | 3 599 | `59 min` |
    | 3 600 | `1 h` |
    | 70 680 | `19 h 38 min` |
    | 86 400 | `1 d` |
    | 97 200 | `1 d 3 h` |
    | −5 | `0 s` |
  - `test_ago`: with `freezeTime()`:
    - `ago(now()->subSeconds(40)) === '40 s ago'`
    - `ago(now()->subMinutes(12)) === '12 min ago'`
    - `ago(now()->addMinute()) === '0 s ago'`
    - `ago(null) === 'never'`
  - `test_ordinal` (data provider): 1 → `1st`, 2 → `2nd`, 3 → `3rd`, 4 → `4th`, 11 → `11th`, 12 → `12th`, 13 → `13th`, 21 → `21st`, 22 → `22nd`, 101 → `101st`, 111 → `111th`.

- [ ] **Step 2: Run it to verify it fails**
  Run: the Docker test command with `--filter=DisplayTimeTest`
  Expected: FAIL (class `App\Support\DisplayTime` not found).

- [ ] **Step 3: Implement** the rules above.

- [ ] **Step 4: Run the tests to verify they pass**
  Run: the same filter, then the full suite.
  Expected: PASS.

- [ ] **Step 5: Commit**
  ```bash
  git add app/Support/DisplayTime.php config/cars-images.php .env.example tests/Feature/Support/DisplayTimeTest.php
  git commit -m "feat: format every displayed time in one place and one timezone"
  ```

### Task 2: Import statuses, claim column and the backfill

**Files:**
- Create: `app/Enums/ImportStatus.php`
- Create: `database/migrations/2026_12_23_100000_add_lifecycle_to_csv_imports_table.php`
- Create: `database/migrations/2026_12_23_100100_add_claimed_at_to_car_searches_table.php`
- Create: `app/Services/Imports/ImportStatusBackfill.php`
- Create: `tests/Concerns/BuildsImports.php`
- Modify: `app/Models/CsvImport.php` (fillable, casts, `$attributes`)
- Modify: `app/Models/CarSearch.php` (fillable `claimed_at`, cast `immutable_datetime`)
- Test: `tests/Feature/Services/Imports/ImportStatusBackfillTest.php`, `tests/Unit/ImportStatusTest.php`

**Interfaces:**
- **Produces:**
  - `ImportStatus` (contract), with `label()` and `isActive()`.
  - `CsvImport::$status` cast to `ImportStatus`, and `started_at`, `paused_at`, `cancelled_at`, `finished_at` cast to `immutable_datetime`.
  - `CsvImport::$attributes = ['status' => 'queued']`, so a freshly created model matches the column default. Without it `$import->status` is null until a refresh, and `ImportResource` would crash.
  - `CarSearch::$claimed_at`.
  - The test trait `Tests\Concerns\BuildsImports::makeImport(array $searchStatuses = ['pending'], array $importAttributes = [], ?User $importer = null): CsvImport`. It creates one search per status (make `Toyota`, model `RAV4`, `from_year = to_year = 1997 + $i`, `images_per_year` 5, `transparent_background` false, `requested_by` the importer). It creates the importer with `User::factory()` when null. Every later PHP task uses it.
  - `ImportStatusBackfill::run(): void`. It uses the query builder (`DB::table`) only, so later model changes cannot break the migration.

- [ ] **Step 1: Write the failing tests**
  - `ImportStatusTest`:
    - `test_labels_and_activity`: `ImportStatus::Queued->label() === 'Queued'`, `Running->isActive() === true`, `Paused->isActive() === false`.
  - `ImportStatusBackfillTest` (uses `RefreshDatabase`, `BuildsImports`):
    - `test_an_import_with_waiting_queries_becomes_paused`: statuses `['completed','pending']` → status `paused`, `paused_at` set.
    - `test_failed_and_stuck_running_count_as_waiting`: `['completed','failed']` and `['running']` imports both → `paused`.
    - `test_an_import_with_nothing_waiting_becomes_finished`: `['completed','completed']` → `finished`, `finished_at` set.
    - `test_stuck_running_queries_go_back_to_pending`: the `running` CSV query → `pending`. A `running` ad-hoc search (`csv_import_id` null) is left alone.
    - `test_backfill_dispatches_no_events`: `Event::fake()`, then run, then `Event::assertNothingDispatched()`.
    - `test_a_new_import_starts_queued`: `CsvImport::create([...])->status === ImportStatus::Queued` without a refresh.

- [ ] **Step 2: Run them to verify they fail**
  Run: the Docker test command with `--filter='ImportStatusTest|ImportStatusBackfillTest'`
  Expected: FAIL (class `App\Enums\ImportStatus` not found).

- [ ] **Step 3: Implement**
  - **Migration `100000`:**
    - `csv_imports.status` string(16), default `'queued'`, indexed.
    - `started_at`, `paused_at`, `cancelled_at`, `finished_at`, all nullable timestamps.
    - Then `app(ImportStatusBackfill::class)->run()`.
    - `down()` drops the columns.
  - **Migration `100100`:** `car_searches.claimed_at`, nullable timestamp.
  - **`ImportStatusBackfill::run()`:**
    1. CSV searches with `status = running` → `pending`.
    2. Each import with any search in `pending | failed` → `paused`, `paused_at = now()`.
    3. Every other import → `finished`, `finished_at` = the latest `updated_at` among its searches, or `now()` when it has none.

- [ ] **Step 4: Run the tests to verify they pass**
  Run: the same command.
  Expected: PASS. Then run the full suite: 363 + new tests, all passing.

- [ ] **Step 5: Commit**
  ```bash
  git add app/Enums app/Models/CsvImport.php app/Models/CarSearch.php app/Services/Imports/ImportStatusBackfill.php database/migrations/2026_12_23_100000_add_lifecycle_to_csv_imports_table.php database/migrations/2026_12_23_100100_add_claimed_at_to_car_searches_table.php tests/Concerns tests/Unit/ImportStatusTest.php tests/Feature/Services/Imports/ImportStatusBackfillTest.php
  git commit -m "feat: give CSV imports a lifecycle status and backfill existing imports"
  ```

### Task 3: Activity log

**Files:**
- Create: `database/migrations/2026_12_23_100200_create_import_events_table.php`
- Create: `app/Models/ImportEvent.php`, `app/Services/Imports/ImportActivity.php`
- Modify: `app/Models/CsvImport.php` (`events(): HasMany`, ordered `occurred_at`, `id`)
- Modify: `app/Services/Imports/CsvQueryImporter.php` (records `uploaded` after the transaction commits, beside the existing rejected-row logging)
- Test: `tests/Feature/Services/Imports/ImportActivityTest.php`, `tests/Feature/Services/Imports/CsvQueryImporterTest.php` (add one test)

**Interfaces:**
- **Consumes:** `BuildsImports::makeImport()` from Task 2.
- **Produces:** `ImportEvent`, with every `TYPE_*` constant from the contract, `details` cast to `array`, `occurred_at` cast to `immutable_datetime`, and `user(): BelongsTo`. Also `ImportActivity::record(CsvImport $import, string $type, string $message, array $details = [], ?User $user = null): ImportEvent`, which sets `occurred_at = now()`.

- [ ] **Step 1: Write the failing tests**
  - `ImportActivityTest`:
    - `test_it_records_an_event_with_who_and_when`: `record($import, ImportEvent::TYPE_PAUSED, 'Paused by Rob', ['x' => 1], $rob)` → one row, with matching `type`, `message`, `details`, `user_id` and `occurred_at` (frozen with `$this->freezeTime()`).
    - `test_events_come_back_in_time_order`: two events, the second recorded after `travel(1)->minutes()` → `$import->events->pluck('type')` is in recording order.
    - `test_deleting_an_import_deletes_its_events` (cascade).
  - `CsvQueryImporterTest`:
    - `test_it_records_the_upload_in_the_activity_log`: importing 2 unique queries as user "Rob" → one `uploaded` event with message `Uploaded by Rob, 2 queries waiting` and `user_id` = Rob.

- [ ] **Step 2: Run them to verify they fail**
  Run: `--filter='ImportActivityTest|CsvQueryImporterTest'`
  Expected: FAIL (table `import_events` does not exist).

- [ ] **Step 3: Implement**
  - The migration follows the contract's `import_events` columns.
  - The importer calls `ImportActivity::record()` once, after `DB::transaction` returns.

- [ ] **Step 4: Run the tests to verify they pass**
  Run: the same filter, then the full suite.
  Expected: PASS.

- [ ] **Step 5: Commit**
  ```bash
  git add database/migrations/2026_12_23_100200_create_import_events_table.php app/Models/ImportEvent.php app/Models/CsvImport.php app/Services/Imports/ImportActivity.php app/Services/Imports/CsvQueryImporter.php tests/Feature/Services/Imports
  git commit -m "feat: record each import's milestones in an activity log"
  ```

### Task 4: Runner state, health and settings

**Files:**
- Create: `database/migrations/2026_12_23_100300_create_runner_states_table.php`
- Create: `app/Models/RunnerState.php`, `app/Services/Runner/RunnerHealth.php`
- Modify: `config/cars-images.php` (add the other seven P1 keys under a new "Background runner" heading; `display_timezone` came in Task 1, with a one-line comment each), `.env.example` (add the seven `CARS_*` lines with their defaults)
- Test: `tests/Feature/Services/Runner/RunnerHealthTest.php`

**Interfaces:**
- **Consumes:** `ImportStatus`, `BuildsImports`.
- **Produces:**
  - `RunnerState::current(): self`, with every timestamp cast `immutable_datetime`.
  - `RunnerHealth`: `lastRanAt()`, `waitingCount()`, `isStalled()`, `isBlocked()`, `blockedUntil()`, exactly as in the contract.
  - Config keys: `runner_max_seconds`, `runner_lock_extra_seconds`, `runner_stale_claim_minutes`, `runner_stale_minutes`, `reuse_days`, `block_default_minutes`, `block_alert_hours`.

- [ ] **Step 1: Write the failing tests** (`RunnerHealthTest`)
  - `test_current_creates_the_single_row_once`: two `current()` calls → `RunnerState::count() === 1`, `id === 1`.
  - `test_waiting_counts_pending_queries_of_active_imports_only`: queued `['pending','completed']` + running `['pending','pending']` + paused `['pending']` + cancelled `['pending']` → `waitingCount() === 3`.
  - `test_not_stalled_when_nothing_waits`: no imports and `last_ran_at` null → `isStalled() === false`.
  - `test_stalled_when_work_waits_and_the_runner_never_ran`: one queued pending import, `last_ran_at` null → `true`.
  - `test_stalled_only_after_the_stale_window`: `last_ran_at = now()->subMinutes(10)` → `false`; `subMinutes(11)` → `true` (with `runner_stale_minutes` 10).
  - `test_blocked_while_blocked_until_is_in_the_future`: `blocked_until = now()->addMinutes(5)` → `isBlocked() === true` and `blockedUntil()` equals it; `subMinute()` → `false`.

- [ ] **Step 2: Run it to verify it fails**
  Run: `--filter=RunnerHealthTest`
  Expected: FAIL (class not found).

- [ ] **Step 3: Implement**
  The `runner_states` columns are as in the contract, including `stall_alert_sent_at`, which only P4 writes. `RunnerHealth` reads `RunnerState::current()` and config. `waitingCount()` is one query: pending `car_searches` joined to `csv_imports` with `status in (queued, running)`.

- [ ] **Step 4: Run the tests to verify they pass**
  Run: the same filter, then the full suite.
  Expected: PASS.

- [ ] **Step 5: Commit**
  ```bash
  git add database/migrations/2026_12_23_100300_create_runner_states_table.php app/Models/RunnerState.php app/Services/Runner/RunnerHealth.php config/cars-images.php .env.example tests/Feature/Services/Runner/RunnerHealthTest.php
  git commit -m "feat: track the background runner's heartbeat and block state"
  ```

### Task 5: Import lifecycle actions and the finished event

**Files:**
- Create: `app/Services/Imports/ImportLifecycle.php`, `app/Exceptions/ImportCancelledException.php`, `app/Events/ImportFinished.php`
- Test: `tests/Feature/Services/Imports/ImportLifecycleTest.php`

**Interfaces:**
- **Consumes:** `ImportActivity::record()`, `ImportEvent::TYPE_*`, `ImportStatus`, `ImportCoverage::for()` (existing; it returns `with_images`, `no_images` and `failed` counts).
- **Produces:**
  - `ImportLifecycle`: `enqueue`, `pause`, `resume`, `cancel`, `retryFailed`, `queuePosition`, `finishIfDone`, with the contract's signatures.
  - `ImportFinished` (uses `Dispatchable`). `ImportCancelledException extends RuntimeException`.
- **Rules:**
  - `enqueue()`:
    - paused → queued, clears `paused_at`, and records `resumed` (`Resumed by {name}`; just `Resumed` when `$user` is null)
    - finished with `pending` rows → queued, clears `finished_at`, no event
    - queued or running → no change
    - cancelled → throws
  - `pause()`: only from queued or running. Sets `paused_at` and records `paused`.
  - `resume()`: only from paused, then as `enqueue()`.
  - `cancel()`:
    - only from queued, running or paused
    - sets `cancelled_at`
    - records `cancelled` with n = the pending count
    - rows keep `pending`
  - `retryFailed()`:
    - cancelled → throws
    - `failed` → `pending`
    - if any changed: status queued, `finished_at` null, records `retried`
    - returns the count
  - `queuePosition()`: the 1-based rank by `id` among queued and running imports, or null.
  - `finishIfDone()`:
    - when the import is queued or running and has no `pending` and no `running` searches: set `finished`, set `finished_at`, record `finished` using the coverage counts, call `ImportFinished::dispatch($import)`, return true
    - otherwise false

- [ ] **Step 1: Write the failing tests** (`ImportLifecycleTest`, `Event::fake([ImportFinished::class])` where needed)
  - `test_pause_and_resume_record_who_did_it`: queued → `pause($rob)` → `paused` with message `Paused by Rob`; `resume($rob)` → `queued` with message `Resumed by Rob`.
  - `test_enqueue_resumes_a_paused_import_and_leaves_an_active_one_alone`.
  - `test_enqueue_requeues_a_finished_import_that_has_pending_rows`.
  - `test_enqueue_refuses_a_cancelled_import`: `expectException(ImportCancelledException::class)`.
  - `test_cancel_keeps_rows_pending_and_says_how_many_did_not_run`: `['completed','pending','pending']` → `cancelled`, both rows still `pending`, message `Cancelled by Rob, 2 queries not run`.
  - `test_retry_failed_requeues_failed_rows`: finished `['failed','failed','completed']` → returns 2, rows `pending`, status `queued`, message `2 failed queries retried by Rob`.
  - `test_retry_failed_refuses_a_cancelled_import`.
  - `test_queue_position_ranks_active_imports_by_id`: imports A (queued), B (paused) and C (running) → A = 1, C = 2, B = null.
  - `test_finish_if_done_finishes_once_and_dispatches_once`: queued `['completed','failed']` → true, `finished`, message `Finished: 0 with images, 1 with no images, 1 failed`, `Event::assertDispatchedTimes(ImportFinished::class, 1)`. A second call → false, still dispatched once.
  - `test_finish_if_done_waits_for_in_flight_queries`: `['completed','running']` → false.

- [ ] **Step 2: Run it to verify it fails**
  Run: `--filter=ImportLifecycleTest`
  Expected: FAIL.

- [ ] **Step 3: Implement** the rules above. Each state change and its event share one `DB::transaction`.

- [ ] **Step 4: Run the tests to verify they pass**
  Run: the same filter, then the full suite.
  Expected: PASS.

- [ ] **Step 5: Commit**
  ```bash
  git add app/Services/Imports/ImportLifecycle.php app/Exceptions/ImportCancelledException.php app/Events/ImportFinished.php tests/Feature/Services/Imports/ImportLifecycleTest.php
  git commit -m "feat: pause, resume, cancel, retry and finish imports"
  ```

### Task 6: Block-safe query runs and reuse of earlier results

**Files:**
- Modify: `app/Services/Search/RunSearchQueryAction.php` (block path)
- Create: `app/Services/Runner/EarlierResultReuser.php`
- Test: `tests/Feature/Services/Search/RunSearchQueryActionTest.php` (change one test), `tests/Feature/Services/Runner/EarlierResultReuserTest.php`

**Interfaces:**
- **Consumes:** `BuildsImports`. For image rows, use the same fields as `Tests\Feature\Api\ApiTestCase::image()`. Add an `addImage(CarSearch $search, array $overrides = []): CarImage` helper to `BuildsImports` rather than copying them into each test.
- **Produces:** `EarlierResultReuser::reuse(CarSearch $search): bool`.
- **Rules:**
  - **On `WikimediaBlockedException`**, `RunSearchQueryAction` sets the query to `pending` and `claimed_at` to null, instead of `failed`. It still writes the block event and the error event, and rethrows. Any other `Throwable` still marks it `failed`.
  - **`reuse()` finds the latest source** with: the same `make`, `model`, `from_year` and `images_per_year`; `status = completed`; a non-null `csv_import_id` different from this one; and `updated_at >= now() - reuse_days days`. The source's import status does not matter.
  - **If found, in one transaction:**
    - copy each of the source's images with `replicate()`, setting `car_search_id` to this query's id, keeping `make_confirmed`, `year_confirmed`, `review_status`, `reviewed_by` and `reviewed_at`, and resetting `download_status` to `not_downloaded` and `download_path` to null
    - copy the source's `commons_category`
    - mark this query `completed`
    - return true. A source with zero images is reused too: it means "ran, found nothing".
  - **Transmission and colour are ignored.**

- [ ] **Step 1: Write the failing tests**
  - `RunSearchQueryActionTest`: rename `test_marks_search_failed_and_logs_block_event_on_429` to `test_a_block_puts_the_search_back_to_pending_and_logs_the_block`, and assert `pending` and `claimed_at` null. The block event and its fields are unchanged.
  - `EarlierResultReuserTest`:
    - `test_it_copies_images_and_completes_the_search`: a source with 2 images, one `review_status = rejected` → true, the new search is `completed` with 2 images, the rejected verdict is kept, and `download_status === 'not_downloaded'`.
    - `test_it_reuses_a_completed_search_that_found_nothing` → true, 0 images, `completed`.
    - `test_it_ignores_results_older_than_the_window`: source `updated_at` = 31 days ago → false, query still `pending`.
    - `test_it_requires_the_same_images_per_year`: source has 10 → false.
    - `test_it_ignores_ad_hoc_searches_and_its_own_import`: source with `csv_import_id` null, or the same import → false.
    - `test_it_ignores_transmission`: source `transmission = 'Manual'`, target `'Automatic'` → true.
    - `test_it_reuses_a_result_from_an_import_that_is_still_running` (Review Focus 4): the source import's status is `running` → true.

- [ ] **Step 2: Run them to verify they fail**
  Run: `--filter='RunSearchQueryActionTest|EarlierResultReuserTest'`
  Expected: FAIL.

- [ ] **Step 3: Implement** the rules above.

- [ ] **Step 4: Run the tests to verify they pass**
  Run: the same filter, then the full suite.
  Expected: PASS.

- [ ] **Step 5: Commit**
  ```bash
  git add app/Services/Search/RunSearchQueryAction.php app/Services/Runner/EarlierResultReuser.php tests/Concerns/BuildsImports.php tests/Feature/Services/Search/RunSearchQueryActionTest.php tests/Feature/Services/Runner/EarlierResultReuserTest.php
  git commit -m "feat: keep blocked queries pending and reuse earlier imports' results"
  ```

### Task 7: The background runner

**Files:**
- Create: `app/Services/Runner/BackgroundRunner.php`, `app/Services/Runner/RunnerReport.php`, `app/Events/WikimediaBlockPersisting.php`
- Test: `tests/Feature/Services/Runner/BackgroundRunnerTest.php`

**Interfaces:**
- **Consumes:**
  - `RunSearchQueryAction::execute()` (Task 6)
  - `EarlierResultReuser::reuse()`
  - `ImportLifecycle::finishIfDone()`
  - `ImportActivity::record()`
  - `RunnerState::current()`, `RunnerHealth::isBlocked()`
  - config `bulk_run_sleep_seconds_between_queries`, plus Task 4's keys
- **Produces:**
  - `BackgroundRunner::run(int $budgetSeconds): RunnerReport`
  - `RunnerReport` (readonly, constructor-promoted, the contract's fields)
  - `WikimediaBlockPersisting` (uses `Dispatchable`)
  - **The `blocked` event's details:** `['retry_at' => <blocked_until ISO-8601 UTC>, 'http_status' => <code>]`. Pages format `retry_at` with `DisplayTime::moment()` instead of reading the time out of the message.
  - **Block-field ownership** (contract). This runner is the only writer of `runner_states.blocked_since`, `blocked_until` and `block_alert_sent_at`:
    - It sets `blocked_since` when an episode starts, only if it is null.
    - It sets `block_alert_sent_at` at the moment it fires `WikimediaBlockPersisting`: once per episode, once `blocked_since` is `block_alert_hours` old.
    - It clears all three when the episode ends, which is the first query that runs against Wikimedia and succeeds. That can only happen after `blocked_until` has passed, because nothing runs before then. A reused result doesn't end an episode, because it made no request.
    - P4 never writes these fields.

**The algorithm.** The tests don't fully fix this order, so follow it:

```
lock = Cache::lock('cars-runner', budget + runner_lock_extra_seconds)
if not lock.get(): return report(lockBusy: true)
try:
  state.last_ran_at = now                                   # heartbeat, every invocation that holds the lock
  CSV searches with status=running and claimed_at < now - runner_stale_claim_minutes
      → status=pending, claimed_at=null
  if health.isBlocked(): alertIfBlockPersists(); return report(blocked: true)
  started = now; processed = 0; exhausted = []
  loop:
    import = lowest-id import with status in (queued, running) and id not in exhausted
    if none: break
    if import.status == queued: status=running, started_at ??= now (record 'started' only when started_at was null)
    search = claim next pending of import (see SQL below)
    if none:
       if lifecycle.finishIfDone(import): finishedImportIds[] = import.id
       exhausted[] = import.id; continue            # never spin on an import with only in-flight rows
    try:
       if reuser.reuse(search): reused++
       else: runSearch.execute(search); ran++; clearBlockEpisode(import)   # records 'unblocked' once if blocked_since was set
    catch WikimediaBlockedException e:
       state.blocked_until = now + (e.retryAfterSeconds ?? block_default_minutes*60)
       state.blocked_since ??= now
       record 'blocked' on import: message "…(retrying {blocked_until in display_timezone, H:i})",
              details {retry_at: blocked_until ISO-8601, http_status: e.statusCode}
       alertIfBlockPersists(); blocked = true; break
    catch Throwable: failed++
    processed++
    if processed > 0 and seconds since started >= budget: break
    sleep(bulk_run_sleep_seconds_between_queries) when > 0, unless the result was reused (no request was made)
finally: lock.release()

alertIfBlockPersists(): if blocked_since <= now - block_alert_hours and block_alert_sent_at is null:
    WikimediaBlockPersisting::dispatch(blocked_since, lowest-id running import or null); block_alert_sent_at = now
clearBlockEpisode(import): if blocked_since not null: record 'unblocked' ("Search resumed");
    blocked_since = blocked_until = block_alert_sent_at = null
```

The claim is one conditional update. Pick the lowest pending id, then claim it:

```php
$claimed = CarSearch::whereKey($id)->where('status', 'pending')
    ->update(['status' => 'running', 'claimed_at' => now()]) === 1;
```

Retry with the next id if the update affected 0 rows.

- [ ] **Step 1: Write the failing tests** (`BackgroundRunnerTest`)
  - **Setup:**
    - `config()->set('cars-images.bulk_run_sleep_seconds_between_queries', 0)`
    - empty-Commons fake: `Http::fake(['*' => Http::response(['query' => ['pages' => []]], 200)])`
    - block fake: `Http::response('Too Many Requests', 429, ['Retry-After' => '600'])`
  - `test_it_runs_pending_queries_and_finishes_the_import`: queued `['pending','pending']`, `run(60)` → both `completed`, import `finished`, `report->ran === 2`, `finishedImportIds === [$import->id]`, `ImportFinished` dispatched once, events in order `started`, `finished`.
  - `test_it_works_oldest_import_first_and_moves_on_within_the_budget`: A and B both queued with one pending each → `run(60)` finishes both. On a fresh pair, `run(0)` processes exactly one query, and it is A's.
  - `test_it_skips_paused_and_cancelled_imports`: paused and cancelled imports with pending rows → `run(60)` → `ran === 0`, rows still `pending`.
  - `test_it_does_not_retry_failed_queries`: queued `['failed']` → `ran === 0`, row still `failed`, import `finished`.
  - `test_a_busy_lock_means_nothing_runs`: hold `Cache::lock('cars-runner', 60)->get()` → `report->lockBusy === true`, nothing sent (`Http::assertNothingSent()`), heartbeat not written.
  - `test_a_dead_runners_lock_expires` (Review Focus 1): take the lock with TTL `50 + 300`, `travel(351)->seconds()` → `run(60)->lockBusy === false`.
  - `test_it_writes_a_heartbeat`: `freezeTime()`, then `run(60)` with nothing to do → `RunnerState::current()->last_ran_at` equals now.
  - `test_stale_claims_return_to_pending` (Review Focus 1): a CSV row `running` with `claimed_at = now()->subMinutes(6)` → after `run(0)`, it was reclaimed and run, so it is `completed`. A row claimed 2 minutes ago stays `running`.
  - `test_an_import_with_only_in_flight_queries_is_skipped_not_spun` (Review Focus 2): queued `['running']` claimed 1 minute ago → `run(60)` returns, `ran === 0`, import still not `finished`.
  - `test_an_import_with_nothing_pending_finishes_and_frees_the_line` (Review Focus 3): an import with zero searches, followed by a queued import with one pending → `run(60)` → the first is `finished`, and the second's query is `completed`.
  - `test_a_block_pauses_the_runner_and_keeps_the_query`: block fake, frozen time → `report->blocked === true`, the row is `pending`, `blocked_until === now + 600 s`, `blocked_since` set, one `blocked` event with message `Paused: Wikimedia asked us to slow down (retrying {now+600s H:i})` and `details['retry_at']` equal to `blocked_until->toIso8601String()`.
  - `test_without_retry_after_the_default_pause_applies`: 429 with no header → `blocked_until === now + 15 min`.
  - `test_while_blocked_nothing_runs`: `blocked_until` in the future → `run(60)` sends nothing, `blocked === true`.
  - `test_the_retry_time_in_the_message_uses_the_display_timezone`: `display_timezone` `Asia/Manila`, time frozen at `2026-12-23 05:00:00` UTC, `Retry-After: 600` → the message ends `(retrying 13:10)`, and `details['retry_at'] === '2026-12-23T05:10:00+00:00'`.
  - **Block-field ownership** (Review Focus 6; the contract makes P1 the only writer):
    - `test_a_second_block_keeps_the_episode_start`: `blocked_since` 1 hour ago, `blocked_until` past, block fake → `blocked_since` unchanged, `blocked_until` = now + 600 s, `block_alert_sent_at` still null.
    - `test_the_first_success_after_a_block_ends_the_episode`: `blocked_since` and `block_alert_sent_at` set, `blocked_until` past → `run(60)` with the empty fake → all three fields null, and one `unblocked` event `Search resumed`.
    - `test_a_reused_result_does_not_end_the_block_episode`: the same state, but the only pending query is reusable → `reused === 1`, `blocked_since` unchanged, no `unblocked` event.
    - `test_no_alert_before_the_alert_window`: `blocked_since = now()->subHours(3)->addMinute()`, `blocked_until` in the future → `WikimediaBlockPersisting` not dispatched, `block_alert_sent_at` null.
    - `test_a_persisting_block_alerts_once`: `blocked_since = now()->subHours(3)->subMinute()`, `blocked_until` in the future → `run(60)` → dispatched once, with that `blocked_since`, and `block_alert_sent_at` = now. Then `travel(1)->minutes()` and `run(60)` again → still dispatched once, and `block_alert_sent_at` unchanged.
  - `test_reused_results_count_as_reused_not_ran`: an earlier import's completed matching search → `reused === 1`, `ran === 0`, `Http::assertNothingSent()`.

- [ ] **Step 2: Run it to verify it fails**
  Run: `--filter=BackgroundRunnerTest`
  Expected: FAIL.

- [ ] **Step 3: Implement** the algorithm above. Elapsed time uses `now()`, so the test clock controls it.

- [ ] **Step 4: Run the tests to verify they pass**
  Run: the same filter, then the full suite.
  Expected: PASS.

- [ ] **Step 5: Commit**
  ```bash
  git add app/Services/Runner app/Events/WikimediaBlockPersisting.php tests/Feature/Services/Runner/BackgroundRunnerTest.php
  git commit -m "feat: run waiting CSV queries in the background under one lock"
  ```

### Task 8: The `cars:run-pending` command and its schedule

**Files:**
- Create: `app/Console/Commands/RunPendingQueries.php`
- Modify: `routes/console.php` (`Schedule::command('cars:run-pending')->everyMinute();`; no `withoutOverlapping()`; delete the `inspire` example)
- Test: `tests/Feature/RunPendingQueriesCommandTest.php`

**Interfaces:**
- **Consumes:** `BackgroundRunner::run()` and `RunnerReport`.
- **Produces:**
  - signature `cars:run-pending {--seconds=}`, with description `Run waiting CSV queries in the background`
  - `--seconds` overrides `runner_max_seconds`
  - always exits `self::SUCCESS`, because a cron job has no one to read failures
  - output, one line:
    - `Another runner is active.` when `lockBusy`
    - otherwise `Ran {ran}, reused {reused}, failed {failed}.`, followed by ` Wikimedia block in force.` when blocked, and ` Finished imports: {ids comma-separated}.` when any finished

- [ ] **Step 1: Write the failing tests**
  - `test_it_runs_with_the_configured_budget`: with one pending query and the empty fake, `artisan('cars:run-pending')` → `expectsOutputToContain('Ran 1, reused 0, failed 0.')`, exit code 0.
  - `test_it_reports_a_busy_lock`: hold the lock → output `Another runner is active.`, exit code 0.
  - `test_it_is_scheduled_every_minute`: `artisan('schedule:list')` → `expectsOutputToContain('cars:run-pending')`, and the line contains `* * * * *`.

- [ ] **Step 2: Run it to verify it fails**
  Run: `--filter=RunPendingQueriesCommandTest`
  Expected: FAIL.

- [ ] **Step 3: Implement** the command and the schedule line.

- [ ] **Step 4: Run the tests to verify they pass**
  Run: the same filter, then the full suite.
  Expected: PASS.

- [ ] **Step 5: Commit**
  ```bash
  git add app/Console/Commands/RunPendingQueries.php routes/console.php tests/Feature/RunPendingQueriesCommandTest.php
  git commit -m "feat: schedule the background runner every minute"
  ```

### Task 9: The panel queues instead of running

**Files:**
- Create: `app/Services/Search/QueueSearchQueries.php`
- Modify: `app/Filament/Resources/SearchQueryResource.php`:
  - the `run` row action
  - the `runSelected` bulk action
  - the table `->header(...)`
- Modify: `app/Filament/Resources/SearchQueryResource/Pages/ListSearchQueries.php`. Remove `runQueue`, `runTotal`, `runProcessed`, `runFailed`, `runActive`, `runBlockMessage`, `runElapsed`, `startBulkRun`, `pauseBulkRun`, `resumeBulkRun`, `cancelBulkRun`, `runNextChunk`, `runSecondsRemaining`, `haltOnBlock` and `finish`. Keep `runnableSearchIds()` and the `runAllPending` header action.
- Modify: `resources/views/filament/bulk-run-progress.blade.php` (display-only)
- Delete: `resources/views/filament/bulk-run-signal.blade.php`, **and** its `->renderHook(PanelsRenderHook::BODY_END, fn (): View => view('filament.bulk-run-signal'))` registration with comment in `app/Providers/Filament/AdminPanelProvider.php`. The script only listens for the `bulk-run-finished` browser event, which `runNextChunk()` dispatched; once that is gone, nothing fires it. Drop the imports `PanelsRenderHook` and `View` too if nothing else uses them.
- Test: rewrite `tests/Feature/Filament/BulkRunProgressTest.php`; update `tests/Feature/Filament/RunCoverageTest.php` (the three `run_all_pending` tests) and `tests/Feature/Filament/SearchQueryResourceTest.php`.

**Interfaces:**
- **Consumes:** `ImportLifecycle::enqueue()`, `ImportCancelledException`, `RunnerHealth`, `DisplayTime::ago()` and `moment()` (Task 1).
- **Produces:**
  - `QueueSearchQueries::queue(array $searchIds, User $user): array{queued:int, skipped_cancelled:int}`, private to P1.
  - Only rows in `pending | failed` count.
  - Rows whose import is `cancelled` are skipped and counted.
  - `failed` → `pending`.
  - `enqueue()` runs once per distinct import.
- **Labels and copy:**
  - `run`: label `Run in background`, still visible for pending and failed rows.
  - `runSelected`: label `Run selected in background`. Its modal description: `Queues every selected query. The server runs them in the background; you can close this tab.`
  - `runAllPending`: label `Run all pending in background ({n})`. Modal description: `{n} queries match the current filters and have not run yet. The server runs them in the background; you can close this tab.`
  - Success toast: title `Queued`, body `{queued} queries queued. The background runner picks them up on its next run.` When `skipped_cancelled > 0`, add ` {k} belong to cancelled imports and were not queued.`
  - The callout shows while `waitingCount() > 0` or `isBlocked()`:
    - heading `Paused: Wikimedia asked us to slow down` when blocked, else `Running in the background`
    - description `{waiting} queries waiting · runner last ran {DisplayTime::ago(lastRanAt)}` (`never` before its first run), followed by ` · retrying at {DisplayTime::moment(blockedUntil)}` when blocked
    - no buttons and no `wire:poll` (the table's existing `->poll('3s')` refreshes it)

- [ ] **Step 1: Write the failing tests**
  - `BulkRunProgressTest`, rewritten:
    - `test_run_selected_queues_and_runs_nothing`: 3 rows (`pending`, `failed`, `completed`) → `callTableBulkAction('runSelected', …)` → `failed` becomes `pending`, `completed` is untouched, the import is `queued`, `Http::assertNothingSent()`.
    - `test_run_selected_resumes_a_paused_import` (Review Focus 5): paused import → `queued`, with a `resumed` event.
    - `test_rows_of_a_cancelled_import_are_not_queued`: a failed row stays `failed`, and the notification says `1 belong to cancelled imports`.
    - `test_the_callout_shows_waiting_work_without_driving_it`: one queued pending row, `last_ran_at` 2 minutes ago → `assertSee('1 queries waiting')`, `assertSee('runner last ran 2 min ago')`, `assertSee('Running in the background')`, `assertDontSee('runNextChunk', escape: false)`, `assertDontSee('wire:poll.keep-alive', escape: false)`.
    - `test_the_callout_reports_a_block`: `blocked_until` 10 minutes ahead → `assertSee('Wikimedia asked us to slow down')`.
    - `test_no_callout_when_nothing_waits`.
  - `RunCoverageTest`:
    - `test_run_all_pending_queues_pending_and_failed_but_not_completed` asserts DB state instead of `runActive` and `runTotal`.
    - `test_run_all_pending_respects_the_active_filters`: with the `not_run` filter, the `failed` row stays `failed`.
  - `SearchQueryResourceTest`:
    - `test_run_action_marks_search_completed_on_success` becomes `test_run_action_queues_the_search` (`pending`, import `queued`, `Http::assertNothingSent()`).
    - delete `test_the_panel_actually_serves_the_signal_script`.

- [ ] **Step 2: Run them to verify they fail**
  Run: `--filter='BulkRunProgressTest|RunCoverageTest|SearchQueryResourceTest'`
  Expected: FAIL.

- [ ] **Step 3: Implement** the changes above.

- [ ] **Step 4: Run the tests to verify they pass**
  Run: the same filter, then the full suite and Pint.
  Expected: PASS. `grep -rn "runNextChunk\|bulk-run-signal\|bulk-run-finished" app resources tests` finds nothing.

- [ ] **Step 5: Commit**
  ```bash
  git add -A app/Services/Search/QueueSearchQueries.php app/Filament/Resources/SearchQueryResource.php app/Filament/Resources/SearchQueryResource/Pages/ListSearchQueries.php resources/views/filament app/Providers/Filament/AdminPanelProvider.php tests/Feature/Filament
  git commit -m "feat: panel Run actions queue work for the background runner"
  ```

### Task 10: The API queues instead of running

**Files:**
- Modify: `app/Http/Resources/Api/V1/ImportResource.php` (`'status' => $this->status->value`, after `duplicates_skipped`)
- Modify: `app/Http/Controllers/Api/V1/RunChunkController.php`
- Delete: `app/Services/Search/RunChunkAction.php`, `app/Services/Search/RunChunkResult.php`, `tests/Feature/Services/Search/RunChunkActionTest.php`
- Modify:
  - `config/cars-images.php`: remove `bulk_run_max_queries_per_chunk`, `bulk_run_max_seconds_per_chunk` and `bulk_run_auto_chunk_seconds`, with their comments; keep `bulk_run_sleep_seconds_between_queries`
  - `.env.example`: remove `CARS_BULK_RUN_MAX_QUERIES` and `CARS_BULK_RUN_MAX_SECONDS`
- Test: rewrite `tests/Feature/Api/RunChunkTest.php`; extend `tests/Feature/Api/ImportTest.php`; regenerate the `mobile/src/api/__fixtures__/` fixtures through `ContractFixturesTest`

**Interfaces:**
- **Consumes:** `ImportLifecycle::enqueue()`, `ImportCancelledException`, `RunnerHealth::isBlocked()` and `blockedUntil()`, the latest `WikimediaBlockEvent::status_code`.
- **Produces:** `POST /api/v1/searches/run-chunk`, with the same route, ability (`search:run`) and throttle (`10,1`).
  - **Response 200:**
    - `outcomes: []`
    - `ran_seconds: 0`
    - `remaining`: this import's `pending` count
    - `blocked`: `{status, retry_after_seconds}` while the runner is blocked, else null. `retry_after_seconds` is the seconds until `blocked_until`, and `status` is the latest block event's code (429 if none).
    - `import_status`: after enqueueing
  - **Response 409** for a cancelled import: `{"message": "This import was cancelled, so it can no longer run."}`
  - `GET /api/v1/imports` and `/imports/{id}` carry `status`.

- [ ] **Step 1: Write the failing tests**
  - `RunChunkTest`. Keep the five ability, validation, auth and policy tests, and replace the three run tests with:
    - `test_it_queues_the_import_and_runs_nothing`: `['pending','pending','completed']` → 200, `outcomes` count 0, `ran_seconds` 0, `remaining` 2, `import_status` `queued`, `Http::assertNothingSent()`.
    - `test_it_resumes_a_paused_import` (Review Focus 5): paused → `import_status` `queued`, plus a `resumed` event.
    - `test_a_cancelled_import_answers_409`: the message from above, and rows unchanged.
    - `test_it_reports_the_runners_current_block`: `blocked_until = now()->addSeconds(600)` (frozen) and a `WikimediaBlockEvent` with `status_code` 429 → `blocked.status` 429, `blocked.retry_after_seconds` 600.
    - `test_a_finished_import_returns_an_empty_success`: kept; `remaining` 0, `import_status` `finished`.
    - `test_any_authenticated_user_may_run_any_import`: now asserts the search stays `pending` and the import is `queued`.
  - `ImportTest`: `test_the_import_carries_its_status`, where both `index` (`data.0.status`) and `show` (`data.status`) equal `queued`.

- [ ] **Step 2: Run them to verify they fail**
  Run: `--filter='RunChunkTest|ImportTest'`
  Expected: FAIL.

- [ ] **Step 3: Implement**
  - Update the controller and the resource, then delete the three files and the config keys.
  - Regenerate the fixtures:
    ```bash
    docker run --rm -u "$(id -u):$(id -g)" -e UPDATE_CONTRACT_FIXTURES=1 -v "$PWD":/app -w /app cars-ci-php:8.3 php artisan test --filter=ContractFixturesTest
    ```
  - Expected diff: only `import.json` and `imports.json`, each gaining `"status": …`.

- [ ] **Step 4: Run the tests to verify they pass**
  Run: the full suite (no env var), then Pint.
  Expected: PASS, with `ContractFixturesTest` green against the regenerated fixtures. `grep -rn "RunChunkAction\|bulk_run_max\|bulk_run_auto" app config tests .env.example` finds nothing.

- [ ] **Step 5: Commit**
  ```bash
  git add -A app/Http app/Services/Search config/cars-images.php .env.example tests/Feature mobile/src/api/__fixtures__
  git commit -m "feat: run-chunk queues the import and reports its status"
  ```

### Task 11: The phone app watches instead of driving

**Files:**
- Modify: `mobile/src/api/schemas.ts`. Add `ImportStatusSchema`, `ImportSchema.status` and `RunChunkResponseSchema.import_status`, as in the contract. Export `type ImportStatus`.
- Modify: `mobile/src/api/hooks/useImports.ts`. Export `fetchImport(id: number): Promise<Import>` and use it in `useImport`.
- Modify: `mobile/src/api/hooks/useBulkRun.ts` (rewrite)
- Modify: `mobile/src/ui/RunProgress.tsx`
- Modify: `mobile/app/(app)/pipeline/[id].tsx`:
  - button label `Run in the background`
  - shown only when `canStartRun(...)`
  - drop `<KeepScreenAwake />`
  - pass the coverage counts to `RunProgress`
- Test: rewrite `mobile/src/api/hooks/__tests__/useBulkRun.test.tsx` and `mobile/src/ui/__tests__/RunProgress.test.tsx`

**Interfaces:**
- **Consumes:** `POST /searches/run-chunk` and `GET /imports/{id}`, as in Task 10.
- **Produces:**
  ```ts
  export type RunStatus = 'idle' | 'queued' | 'running' | 'paused' | 'cancelled' | 'finished';
  export function canStartRun(status: RunStatus, notRun: number): boolean; // notRun > 0 && status is idle | paused | finished
  export function useBulkRun(csvImportId: number): {
    status: RunStatus;          // the import's server status; 'idle' until it loads
    isStarting: boolean;
    error: string | null;       // the 409 message for a cancelled import
    start: () => Promise<void>; // POST run-chunk once, then invalidate queryKeys.import(id)
  };
  // RunProgress props: { status: RunStatus; total: number; done: number; failed: number }
  ```
- **Behaviour:**
  - The hook polls with `useQuery({ queryKey: queryKeys.import(id), queryFn: () => fetchImport(id), refetchInterval: q => (q.state.data?.status === 'queued' || q.state.data?.status === 'running') ? 5000 : false })`.
  - On an `ApiError` with status 409, it sets `error` from the response message, and the status becomes `cancelled` after the next refetch.
  - When the status changes to `finished`, it invalidates `['searches']`.
- **RunProgress copy:**
  - `queued`: `Waiting in line · {done} of {total}`
  - `running`: `Running in the background · {done} of {total}`
  - `paused`: `Paused · {done} of {total}`
  - `cancelled`: `Cancelled · {done} of {total} ran`
  - `finished`: `Finished · {done} of {total}`
  - When `failed > 0`, add a second line, `{failed} failed`.
  - For queued and running only, add a note: `The server keeps going even if you close the app.`
  - `idle` renders nothing. No Pause or Resume buttons.
- **The screen** passes `total = coverage.total`, `done = coverage.searched`, `failed = coverage.failed`.

- [ ] **Step 1: Write the failing tests**
  - `useBulkRun.test.tsx`. Spy on `client.apiRequest` and route by path:
    - `it('asks the server once and does not loop')`: after `start()`, `/searches/run-chunk` is called exactly once.
    - `it('polls the import every 5 seconds while it is running')`: with fake timers, `/imports/12` returns `running` then `finished`; advancing 5000 ms makes 2 calls; advancing another 10000 ms adds none.
    - `it('reports a cancelled import')`: `run-chunk` rejects with `ApiError` status 409 → `error` is the message.
    - `it('is idle until the import loads')`.
    - `it('offers a start only when there is work and nothing is running')`: `canStartRun('paused', 3) === true`, `canStartRun('running', 3) === false`, `canStartRun('cancelled', 3) === false`, `canStartRun('finished', 0) === false`.
  - `RunProgress.test.tsx`:
    - one test per status's exact copy
    - `it('shows failures on their own line')`
    - `it('renders nothing when idle')`
    - `it('offers no pause or resume')`: `queryByText('Pause')` and `queryByText('Resume')` are null.

- [ ] **Step 2: Run them to verify they fail**
  Run: `cd mobile && npx jest src/api/hooks/__tests__/useBulkRun.test.tsx src/ui/__tests__/RunProgress.test.tsx`
  Expected: FAIL. Escape `(app)` in Jest path patterns if you pass the screen's path.

- [ ] **Step 3: Implement** the changes above.

- [ ] **Step 4: Run the tests to verify they pass**
  Run: `cd mobile && npx jest && npm run typecheck && npm run lint`
  Expected: all green; the Jest count is about the 182 baseline plus or minus the rewritten tests.

- [ ] **Step 5: Commit**
  ```bash
  git add mobile/src mobile/app
  git commit -m "feat(mobile): queue imports and watch their progress instead of driving runs"
  ```

### Task 12: Verify, server steps, PR

- [ ] **Step 1: Full verification**
  - Run: the full PHP suite, Pint `--test`, and in `mobile/` `npx jest && npm run typecheck && npm run lint`.
  - Expected: all green, with 0 failures. A failure count near 62 means you are not in the container.
- [ ] **Step 2: Try the runner locally against the empty fake** (optional but quick)
  Run: `php artisan cars:run-pending --seconds=5` in the Docker stack, with a small CSV uploaded.
  Expected: `Ran N, reused 0, failed 0.` and the import is `finished`.
- [ ] **Step 3: Push and open the PR**
  - Push `feat/p1-background-runner` and open a PR to `main`.
  - Body:
    - what changed, task by task, in one line each
    - the **Server steps** S1–S3 as a checklist, marked "must be done before merge"
    - S4 as "after merge"
  - End the body with `🤖 Generated with [Claude Code](https://claude.com/claude-code)`.
- [ ] **Step 4:** Allan does S1–S3. Only then merge. After the deploy, do S4.

## Server steps

Allan does these in SiteGround's Site Tools. They create no code files; code arrives through the deploy.

**S0. Find the two values every command below needs.**
- **The app directory:** the `DEPLOY_PATH` value you saved for the GitHub deploy secret. Over SSH (DEPLOYMENT.md §2): `cd <DEPLOY_PATH> && pwd`. The printed absolute path is `APP_DIR`.
- **The PHP binary:** run `type -P php; php -v | head -n 1` in that SSH session. If the second line says 8.3 or newer, `PHP` is the full path on the first line. Otherwise use the `PHP_BIN` value from your deploy secrets, for example `/usr/local/php83/bin/php` (DEPLOYMENT.md §6.1). Always use the full path, never a bare `php`: cron can have a different `PATH` from SSH.

**S1. Create the runner's cron job (before merge).**
1. Go to **Site Tools → Devs → Cron Jobs**.
2. Under **Create New Cron Job**, in **Command**, enter:
   ```
   cd APP_DIR && PHP artisan schedule:run >/dev/null 2>&1
   ```
3. For **Interval**, choose the shortest the page offers ("Every minute" if it is there). **Write down the shortest interval offered.**
4. Click **Create**.

Until P1 deploys, `schedule:run` finds nothing scheduled and does nothing. Deleting this cron job later stops all background runs, and re-creating it resumes them.

**S2. Measure how long SiteGround lets a process live (before merge).**
1. In the same page, create a second cron job, with the same interval as S1, and this command. It runs once (the marker file stops repeats) and logs a timestamp every 10 seconds for 30 minutes:
   ```
   [ -e "$HOME/cron-probe.started" ] || { touch "$HOME/cron-probe.started"; ulimit -a > "$HOME/cron-probe.limits" 2>&1; for i in $(seq 1 180); do date -Is >> "$HOME/cron-probe.log"; sleep 10; done; echo done >> "$HOME/cron-probe.log"; }
   ```
   The command has no `%` on purpose: cron turns an unescaped `%` into a line break.
2. Wait one cron interval plus 35 minutes (the probe starts at the next cron tick), then over SSH run `head -n 1 ~/cron-probe.log; tail -n 2 ~/cron-probe.log; grep -i time ~/cron-probe.limits`.
   - **The last line is `done`:** processes live at least 30 minutes.
   - **No `done`:** the lifetime is the last timestamp minus the first.
   - **The `time` line** is the CPU time limit for one process. Sleeping and waiting don't count toward it.
3. Delete the probe cron job (trash icon), then `rm ~/cron-probe.log ~/cron-probe.started ~/cron-probe.limits`.

**S3. Fit the settings to what you found (before merge)** (spec §6.10).

| Shortest interval (S1) | Lifetime (S2) | What to do |
|---|---|---|
| 1 minute | any | Nothing; the defaults fit. |
| N minutes (N > 1) | longer than (N × 60) − 60 seconds | Add `CARS_RUNNER_MAX_SECONDS` = (N × 60) − 60 and `CARS_RUNNER_STALE_MINUTES` = N + 10 to `APP_DIR/.env`. For example: N = 5 → 240 and 15; N = 15 → 840 and 25; N = 30 → 1740 and 40. |
| N minutes (N > 1) | (N × 60) − 60 seconds or less | **Stop: don't merge.** The runner would sit idle most of the time, and a second trigger is needed (spec §6.10, third case). Take the two numbers back to a design chat. |

The cost of a budget this close to the interval: a killed runner's lock (budget + 300 seconds) can outlive the next cron tick, so that tick is lost.

Also add `CARS_DISPLAY_TIMEZONE`, set to the timezone Rob reads times in, as a PHP zone name (for example `Asia/Manila` or `America/New_York`). Without it, every time in the panel shows in UTC. This one never blocks the merge.

After editing `.env` (`nano APP_DIR/.env` over SSH, or **Site Tools → Site → File Manager**), run:

```
cd APP_DIR && PHP artisan config:cache
```

**S4. Check it works (after merge and deploy).**
1. In the panel, open **Search Queries**. Every import that existed before the deploy is now **paused**.
2. Filter to one small old import, select a few `pending` rows, and click **Run selected in background**.
3. The callout appears: "Running in the background · N queries waiting". Within one cron interval:
   - its "runner last ran" time is recent
   - the rows turn `completed`
   - the callout disappears once nothing waits
4. If "runner last ran" stays at "never" after two intervals, the cron command in S1 is wrong. Check the path and the PHP binary from S0.

## Self-review notes

- **Spec coverage:**
  - `DisplayTime` and `display_timezone` (contract; P3–P5 consume them): Task 1.
  - §6.1 statuses, rules and backfill: Tasks 2 and 5.
  - block-field ownership (contract): Task 7's ownership tests.
  - §6.2 steps 1–8: Task 7.
  - reuse: Task 6.
  - the `pending` block path: Task 6.
  - queue-only panel, API and phone: Tasks 9–11.
  - §6.9 steps 1 and 1a: S1–S2.
  - §6.10: S3.
  - §12 resolutions: Tasks 2, 6, 10 and 11.
- **Left to later phases on purpose:**
  - the import page, buttons and runner banner (P3), which formats `details['retry_at']` with `DisplayTime::moment()`
  - the listeners for `ImportFinished` and `WikimediaBlockPersisting` (P4)
  - the upload caps (P2)
