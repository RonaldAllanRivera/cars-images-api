# Unattended Runs — Cross-Phase Contract

**Spec:** [`docs/superpowers/specs/2026-12-23-unattended-runs-and-browser-downloads-design.md`](../specs/2026-12-23-unattended-runs-and-browser-downloads-design.md)

The six phase plans (P1–P6) run in separate chats on separate branches. This
file fixes every name that one phase **produces** and a later phase
**consumes**, so the phases fit together without seeing each other's code.

**Rules**
- Use these names exactly.
- A plan may add private helpers freely. Anything public that another phase
  needs must first be added here, in the same PR as the code that introduces
  it.
- When code and this file disagree, the code on `main` wins. Fix this file in
  the same PR.

## Branches and order

| Phase | Plan | Branch | Starts after |
|---|---|---|---|
| P1 | `2026-12-23-unattended-runs-p1-runner.md` | `feat/p1-background-runner` | PR #4 merged; this docs PR merged |
| P2 | `2026-12-23-unattended-runs-p2-big-uploads.md` | `feat/p2-big-uploads` | P1 merged |
| P3 | `2026-12-23-unattended-runs-p3-import-page.md` | `feat/p3-import-page` | P1 merged |
| P4 | `2026-12-23-unattended-runs-p4-notifications.md` | `feat/p4-notifications` | P1 merged |
| P5 | `2026-12-23-unattended-runs-p5-browser-download.md` | `feat/p5-browser-download` | P3 merged |
| P6 | `2026-12-23-unattended-runs-p6-rollout.md` | `docs/p6-rollout` | P2, P3, P4, P5 merged; **PR #3** merged (P6 edits the PLAN.md "Still open" list that only PR #3 has) |

P2, P3 and P4 run in parallel. P1 and P4 also change the mobile app, so merging either republishes the mobile web build. P3 and P4 both edit
`app/Providers/Filament/AdminPanelProvider.php`; whichever merges second
rebases and keeps both changes.

## Running things

- **PHP tests:** host PHP has no `pdo_sqlite`. From the repo root:
  `docker run --rm -u "$(id -u):$(id -g)" -v "$PWD":/app -w /app cars-ci-php:8.3 php artisan test`.
  Filter with `--filter=ClassName`. Start Docker Desktop first if `docker info`
  fails: `systemctl --user start docker-desktop`.
- **Pint:** the same container, `vendor/bin/pint --test`.
- **Mobile:** `cd mobile && npx jest` on the host. Run the typecheck and
  lint as in `mobile/package.json`.
- **Baseline:** 363 PHP tests and 182 Jest tests passing. Every phase ends
  green.
- **Merging to `main` deploys to production** (SiteGround). Each plan lists
  the server steps that must happen before or after its merge.

## Data (P1 unless marked)

**`csv_imports`** gains:
- `status` string(16), default `'queued'`, indexed
- `started_at`, `paused_at`, `cancelled_at`, `finished_at`: nullable timestamps

**`car_searches`** gains:
- `claimed_at`: nullable timestamp, set when the runner claims a query

**`import_events`** (new table):
- `id`
- `csv_import_id`: FK, cascade on delete
- `type`: string(32)
- `message`: string
- `details`: nullable json
- `user_id`: nullable FK, null on delete
- `occurred_at`: timestamp, indexed

**`runner_states`** (new, single row, `id = 1`):
- `id`
- `last_ran_at`, `blocked_until`, `blocked_since`, `block_alert_sent_at`,
  `stall_alert_sent_at`: nullable timestamps
- `timestamps`

**P4:** Laravel's `notifications` table (`php artisan make:notifications-table`).

**P5:**
- **`download_runs`:**
  - `id`
  - `csv_import_id`: FK, cascade
  - `user_id`: FK
  - `mode`: string(8), `'all'` or `'new'`
  - `image_count`, `part_size`, `part_count`: unsigned integers
  - `image_ids`: json, the frozen ordered list
  - `started_at`, `finished_at`: `finished_at` nullable
  - `timestamps`
- **`download_parts`:**
  - `id`
  - `download_run_id`: FK, cascade
  - `part_number`: unsigned smallint
  - `saved_count`, `failed_count`: unsigned integers
  - `failures`: nullable json, a list of `{image_id, reason}`
  - `saved_at`: timestamp
  - unique (`download_run_id`, `part_number`)
- **`car_images`** gains:
  - `downloaded_at`: nullable timestamp, indexed
  - `downloaded_by`: nullable FK to users, null on delete

## PHP types

```php
// P1 — app/Enums/ImportStatus.php
enum ImportStatus: string {
    case Queued = 'queued'; case Running = 'running'; case Paused = 'paused';
    case Cancelled = 'cancelled'; case Finished = 'finished';
    public function label(): string;   // "Queued", "Running", …
    public function isActive(): bool;  // Queued|Running
}
// CsvImport casts 'status' => ImportStatus::class.

// P1 — app/Models/ImportEvent.php (belongsTo CsvImport, belongsTo User as 'user')
const TYPE_UPLOADED = 'uploaded';           const TYPE_STARTED = 'started';
const TYPE_BLOCKED = 'blocked';             const TYPE_UNBLOCKED = 'unblocked';
const TYPE_PAUSED = 'paused';               const TYPE_RESUMED = 'resumed';
const TYPE_CANCELLED = 'cancelled';         const TYPE_FINISHED = 'finished';
const TYPE_RETRIED = 'retried';             const TYPE_NOTIFIED = 'notified';            // P4 writes
const TYPE_DOWNLOAD_STARTED = 'download_started';      // P5 writes
const TYPE_DOWNLOAD_RESUMED = 'download_resumed';      // P5 writes
const TYPE_DOWNLOAD_FINISHED = 'download_finished';    // P5 writes
// CsvImport::events(): HasMany ordered by occurred_at, id.

// P1 — app/Services/Imports/ImportActivity.php
public function record(CsvImport $import, string $type, string $message,
                       array $details = [], ?User $user = null): ImportEvent;

// P1 — CsvQueryImporter records TYPE_UPLOADED after its transaction commits.

// "Waiting" has two deliberate meanings:
//   RunnerHealth::waitingCount() (P1): pending queries in queued|running imports — what the runner will do next.
//   P2's upload ceiling (private): pending queries in queued|running|paused imports — paused work still counts.

// P1 — app/Models/RunnerState.php
public static function current(): self;     // firstOrCreate(['id' => 1])

// P1 — app/Services/Runner/RunnerHealth.php
public function lastRanAt(): ?CarbonImmutable;
public function waitingCount(): int;          // pending queries in queued|running imports
public function isStalled(): bool;            // waitingCount() > 0 && (lastRanAt null || older than runner_stale_minutes)
public function isBlocked(): bool;            // blocked_until in the future
public function blockedUntil(): ?CarbonImmutable;

// P1 — app/Services/Imports/ImportLifecycle.php  (every method records its ImportEvent)
public function enqueue(CsvImport $import, ?User $user = null): void;   // paused→queued; finished-with-pending→queued; cancelled: throws ImportCancelledException
public function pause(CsvImport $import, User $user): void;
public function resume(CsvImport $import, User $user): void;
public function cancel(CsvImport $import, User $user): void;
public function retryFailed(CsvImport $import, User $user): int;        // failed→pending, import→queued; returns count; cancelled: throws
public function queuePosition(CsvImport $import): ?int;                 // 1-based among queued|running by id; null otherwise
public function finishIfDone(CsvImport $import): bool;                  // no pending left → finished, event, dispatch ImportFinished
// app/Exceptions/ImportCancelledException.php (extends RuntimeException)

// P1 — app/Events/ImportFinished.php
public function __construct(public CsvImport $import) {}
// P1 — app/Events/WikimediaBlockPersisting.php (fired once per block episode, after block_alert_hours)
public function __construct(public CarbonImmutable $blockedSince, public ?CsvImport $runningImport) {}

// P1 — app/Services/Runner/BackgroundRunner.php
public function run(int $budgetSeconds): RunnerReport;   // lock name 'cars-runner'
// P1 — app/Services/Runner/RunnerReport.php (readonly)
public int $ran; public int $reused; public int $failed;
public bool $lockBusy; public bool $blocked; /** @var list<int> */ public array $finishedImportIds;

// P1 — app/Services/Runner/EarlierResultReuser.php
public function reuse(CarSearch $search): bool;   // copied images + marked completed

// P1 — command
// app/Console/Commands/RunPendingQueries.php  signature: cars:run-pending {--seconds=}
// routes/console.php: Schedule::command('cars:run-pending')->everyMinute();

// P2 — CreateCsvImport private const ESTIMATED_SECONDS_PER_QUERY_LOW = 2, ESTIMATED_SECONDS_PER_QUERY_HIGH = 5
//      (upload-page time estimate; P6 Task 7 may adjust them after measuring production)

// P3 — app/Services/Imports/ImportProgress.php
public function for(CsvImport $import): ImportProgressData;
// app/Services/Imports/ImportProgressData.php (readonly)
public int $total; public int $done; public int $withImages; public int $noImages;
public int $failed; public int $waiting; public int $percent; public ?int $etaSeconds;
public int $imageCount; public int $rejectedImageCount;

// P1 — app/Support/DisplayTime.php  (all user-facing times go through this; app runs in UTC; P3/P4/P5 consume)
public static function moment(?CarbonInterface $at): string;     // e.g. "Dec 23 13:02" in display_timezone
public static function ago(?CarbonInterface $at): string;        // e.g. "40 s ago"
public static function duration(int $seconds): string;           // e.g. "19 h 38 min"
public static function ordinal(int $n): string;                  // "1st", "2nd"
// DisplayTime::moment(null) returns '–'; DisplayTime::ago(null) returns 'never'.
// ImportEvent TYPE_BLOCKED details: ['retry_at' => ISO-8601 UTC, 'http_status' => int]; pages format retry_at
// with DisplayTime::moment(). run-chunk's blocked.status comes from the latest WikimediaBlockEvent (429 if none).
// P3 — app/Filament/Support/SearchQueriesUrl.php
public static function make(?int $importId, array $filters): string;   // filtered Search Queries list URL
// P3 — app/Services/Downloads/DownloadStatusLabel.php  (P3 returns '–'; P5 replaces the body)
public static function for(CsvImport $import): string;           // '–' | 'part {n}/{m}' | 'Done ✓'
// P3 — ViewCsvImport::homeData(): array is public; the P5 slot sits between the search meter and the activity log.

// P1 owns the runner_states block fields: sets blocked_since when an episode starts (if null),
// sets block_alert_sent_at when it fires WikimediaBlockPersisting, and clears blocked_since,
// blocked_until and block_alert_sent_at when the episode ends. P4 never writes them.

// P4 — ErrorEvent::CONTEXT_NOTIFICATION = 'notification' (mail failures). Touches the mobile app:
// ErrorContextSchema, HealthSummarySchema.errors_by_context_last_7d, format/errorContext.ts, fixtures.
// P4 — app/Support/AdminAlertEmail.php
public static function get(): ?string;   // trimmed cars-images.admin_alert_email, blank → null
// P4 — app/Notifications/ImportFinishedNotification.php     (mail + database)
// P4 — app/Notifications/WikimediaBlockPersistingNotification.php (mail + database)
// P4 — app/Notifications/RunnerStalledNotification.php      (mail, on-demand to admin_alert_email)
// P4 — app/Services/Runner/RunnerStallAlerter.php
public function check(): void;   // sends RunnerStalledNotification once per stall; clears stall_alert_sent_at when healthy

// P5 — app/Services/Downloads/BrowserDownloadPlanner.php
public function start(CsvImport $import, User $user, string $mode): DownloadRun;          // 'all' | 'new'
public function part(DownloadRun $run, int $partNumber): array;   // list<array{image_id:int, filename:string, fetch_url:string, csv:array<string,string>}>
public function recordPart(DownloadRun $run, int $partNumber, array $savedImageIds,
                           array $failures, User $user): DownloadPart;
public function resumable(CsvImport $import, User $user): ?DownloadRun;   // latest unfinished run
// P5 also adds (P5-only; listed so P6's docs can name them):
//   part entries additionally carry original_url and original_extension (browser falls back to the
//   original when the 1920 px thumbnail returns 4xx or will not decode);
//   BrowserDownloadPlanner::preview(), ::markResumed(), ::zipBasename();
//   DownloadPreview, DownloadSectionData, WikimediaFetchUrl, DownloadFilenames, DownloadUnavailableException;
//   ViewCsvImport uses trait HandlesBrowserDownload: startBrowserDownload, resumeBrowserDownload,
//   browserDownloadPart, reportBrowserDownloadPart (Livewire, signed-in users only);
//   ZIP library: fflate 0.8.4 (MIT), UMD build committed; scripts registered with FilamentAsset;
//   /public/js/app added to .gitignore; CI test job gains `node --test tests/js/`.
// app/Models/DownloadRun.php, app/Models/DownloadPart.php
```

## Config keys (`config/cars-images.php`)

| Key | Env | Default | Phase |
|---|---|---|---|
| `runner_max_seconds` | `CARS_RUNNER_MAX_SECONDS` | 50 | P1 |
| `display_timezone` | `CARS_DISPLAY_TIMEZONE` | UTC | P1 |
| `runner_lock_extra_seconds` | `CARS_RUNNER_LOCK_EXTRA_SECONDS` | 300 | P1 |
| `runner_stale_claim_minutes` | `CARS_RUNNER_STALE_CLAIM_MINUTES` | 5 | P1 |
| `runner_stale_minutes` | `CARS_RUNNER_STALE_MINUTES` | 10 | P1 |
| `reuse_days` | `CARS_REUSE_DAYS` | 30 | P1 |
| `block_default_minutes` | `CARS_BLOCK_DEFAULT_MINUTES` | 15 | P1 |
| `block_alert_hours` | `CARS_BLOCK_ALERT_HOURS` | 3 | P1 |
| `admin_alert_email` | `CARS_ADMIN_ALERT_EMAIL` | null | P4 |
| `csv_import_max_combos` | (existing) | **50000** | P2 |
| `csv_import_max_projected_images` | (existing) | **250000** | P2 |
| `csv_import_max_upload_kb` | (existing) | **25600** | P2 |
| `csv_import_max_waiting` | `CSV_IMPORT_MAX_WAITING` | 100000 | P2 |
| `download_part_size` | `CARS_DOWNLOAD_PART_SIZE` | 200 | P5 |
| `download_concurrency` | `CARS_DOWNLOAD_CONCURRENCY` | 3 | P5 |

`bulk_run_sleep_seconds_between_queries` stays (the runner uses it). P1
removes `bulk_run_max_queries_per_chunk`, `bulk_run_max_seconds_per_chunk` and
`bulk_run_auto_chunk_seconds`, and their `.env.example` lines, once nothing
reads them.

## API (P1)

- `ImportResource` gains `'status' => $this->status->value`.
- `POST /api/v1/searches/run-chunk` keeps its request, route, ability and
  throttle. It calls `ImportLifecycle::enqueue()` and runs nothing. Response:
  - `outcomes: []`
  - `ran_seconds: 0`
  - `remaining`: this import's `pending` count
  - `blocked`: the runner's current block (`{status, retry_after_seconds}` or
    null)
  - plus `import_status`

  For a cancelled import it answers **409** with `{message}`. Keep the
  existing JSON key casing of `RunChunkResult`.
- **Mobile `schemas.ts`:**
  - `ImportStatusSchema = z.enum(['queued','running','paused','cancelled','finished'])`
  - `ImportSchema.status: ImportStatusSchema.optional()`
  - `RunChunkResponse.import_status: ImportStatusSchema.optional()`
- The mobile hook polls `GET /api/v1/imports/{id}` (read throttle, 120/min)
  every 5 s while `status` is queued or running.

## Panel (P3 unless marked)

- **P1** removes the `BODY_END` render hook `filament.bulk-run-signal` and its view (it listened for `bulk-run-finished`, which only `runNextChunk()` fired).
- **P1** makes the Search Queries progress callout (`bulk-run-progress.blade.php`) display-only: it polls to refresh its numbers and drives nothing, because P1 removes `runNextChunk()`.
- `ViewCsvImport` is the import home page. Its header actions are Pause,
  Resume, Cancel and Retry failed, which call `ImportLifecycle`.
- **P5** adds a Download section to the same page, rendered by
  `resources/views/filament/import/download-section.blade.php`. P3 leaves a
  `@includeIf('filament.import.download-section', ['import' => $record])`
  slot where the Download meter goes.
- **Runner banner:** render hook `PanelsRenderHook::BODY_START` → view
  `filament.runner-banner`, shown when `RunnerHealth::isStalled()`.
- **P4:** `->databaseNotifications()` on the panel; the stall check runs from
  the same `BODY_START` hook through `RunnerStallAlerter::check()`. P4 adds
  its own hook registration.

## Activity messages (exact copy)

| Type | Message |
|---|---|
| uploaded | `Uploaded by {name}, {n} queries waiting` |
| started | `Search started` |
| blocked | `Paused: Wikimedia asked us to slow down (retrying {H:i})` |
| unblocked | `Search resumed` |
| paused | `Paused by {name}` |
| resumed | `Resumed by {name}` |
| cancelled | `Cancelled by {name}, {n} queries not run` |
| finished | `Finished: {withImages} with images, {noImages} with no images, {failed} failed` |
| retried | `{n} failed queries retried by {name}` |
| notified | `Emailed {name}` |
| download_started | `Download started by {name}: {images} images in {parts} parts` |
| download_resumed | `Download resumed by {name} from part {part}` |
| download_finished | `Download finished by {name}: {saved} saved, {failed} failed` |
