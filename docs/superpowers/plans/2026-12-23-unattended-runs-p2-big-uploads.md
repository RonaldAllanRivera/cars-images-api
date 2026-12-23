# P2 Big Uploads Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Let one upload carry up to 50,000 unique queries in a file of up to 25 MB, and refuse uploads that would push the total waiting work across all imports past 100,000 queries.

**Architecture:** Every cap is checked in `CsvQueryImporter`, which both the panel's Upload CSV page and `POST /api/v1/imports` call. The file-size cap stays in config. One line in `AppServiceProvider` sets Livewire's own temporary-upload rule from it, so the browser upload path and the form rule always agree. The upload page's notes are rewritten for background runs (P1).

**Tech Stack:** Laravel 13, Filament 5, Livewire 4, PHPUnit 12, SQLite in tests.

**Spec:** [`docs/superpowers/specs/2026-12-23-unattended-runs-and-browser-downloads-design.md`](../specs/2026-12-23-unattended-runs-and-browser-downloads-design.md), sections 6.3, 6.8 and 6.9 step 2. Names follow [`2026-12-23-unattended-runs-00-contract.md`](2026-12-23-unattended-runs-00-contract.md).

## Before you start

- **P1 must be merged.** This plan uses its `App\Enums\ImportStatus` and the `csv_imports.status` column. Check that the file exists:
  - Run: `git fetch origin && git show origin/main:app/Enums/ImportStatus.php | head -5`
  - Expected: the enum's opening lines. If they're missing, stop: P1 isn't merged yet.
- **Branch:** `git switch -c feat/p2-big-uploads origin/main`
- **Tests run in Docker.** Host PHP has no `pdo_sqlite`. From the repo root:
  `docker run --rm -u "$(id -u):$(id -g)" -v "$PWD":/app -w /app cars-ci-php:8.3 php artisan test`
  - Narrow it with `--filter=ClassName`.
  - If `docker info` fails, run `systemctl --user start docker-desktop` first.
  - Pint: the same container with `vendor/bin/pint --test`.
  - Below, `…` stands for the `docker run … cars-ci-php:8.3` prefix.
- **Merging to `main` deploys to production.** Do the server steps at the end before Rob uploads a big file.

## Global Constraints

- `csv_import_max_combos` default **50000** (env `CSV_IMPORT_MAX_COMBOS`).
- `csv_import_max_projected_images` default **250000** (env `CSV_IMPORT_MAX_PROJECTED_IMAGES`).
- `csv_import_max_upload_kb` default **25600** (env `CSV_IMPORT_MAX_UPLOAD_KB`), which is 25 MB.
- `csv_import_max_waiting` default **100000** (env `CSV_IMPORT_MAX_WAITING`). This is the contract's config key.
- **"Waiting" means** `car_searches.status = 'pending'` in an import whose status is `queued`, `running` or `paused`.
  - Paused imports count, because Resume runs them.
  - Cancelled and finished imports don't, because the runner never takes their queries (spec §6.1).
  - `failed` queries don't, because the runner never retries them on its own.
- **"Exceed" means strictly greater than.** An upload that lands exactly on a limit is accepted.
- No new value in `car_searches.status`. The mobile app's `SearchStatusSchema` is a strict enum.
- On the server, PHP `upload_max_filesize` and `post_max_size` must be ≥ **32M**.
- The whole PHP suite and Pint stay green. Baseline: 363 tests plus whatever P1 added.

## Review Focus

1. **Production `.env` still pins the old caps.** For example `CSV_IMPORT_MAX_COMBOS=1000` would override the new defaults, so Rob's file would still be refused. Covered by server step 2: inspect and update `.env`, then `config:cache`.
2. **A 12–25 MB file sent from a real browser** goes through Livewire's own temporary-upload rule (12 MB by default) before the form sees it. Task 2 pins the rule. Server step 3 uploads a 16 MB file to prove it in production.
3. **`post_max_size` below the file size** makes PHP drop the request body, and the user sees a generic upload error. Covered by server step 1.
4. **Paused imports count toward the ceiling.** P1 backfills old imports that still have work as `paused`, so an old import Allan forgot about can block Rob's upload. The refusal must say how many queries are waiting. Task 1 tests that paused imports count and cancelled ones don't.
5. **An Excel "CSV UTF-8" export starts with a byte-order mark.** The header then reads `\u{FEFF}Make`, and the importer rejects a valid file as "Missing required columns: Make". Task 1 adds a test and strips the BOM.

---

### Task 1: New caps, the waiting ceiling and BOM handling in the importer

**Files:**
- Modify: `config/cars-images.php`
  - defaults of `csv_import_max_combos`, `csv_import_max_upload_kb` and `csv_import_max_projected_images`
  - the projected-images comment, which describes "1,000 queries x 5 images = 5,000" and ZIP counts
  - a new key `csv_import_max_waiting` with a comment
- Modify: `.env.example`. Set `CSV_IMPORT_MAX_COMBOS`, `CSV_IMPORT_MAX_UPLOAD_KB` and `CSV_IMPORT_MAX_PROJECTED_IMAGES` to the new values. Add `CSV_IMPORT_MAX_WAITING=100000` with a one-line comment after the projected-images line.
- Modify: `app/Services/Imports/CsvQueryImporter.php`
- Test: `tests/Feature/Services/Imports/CsvQueryImporterTest.php`

**Interfaces:**
- Consumes (P1):
  - `App\Enums\ImportStatus::{Queued, Running, Paused, Cancelled, Finished}`
  - `CsvImport` casts `status` to `ImportStatus`
  - `CsvImport::events()`
  - P1 already makes a new import `queued` (column default) and records `ImportEvent::TYPE_UPLOADED` through `ImportActivity::record()`
- Produces:
  - config key `cars-images.csv_import_max_waiting`
  - a private `CsvQueryImporter::waitingQueryCount(): int`
  - a new `CsvImportException` message for the waiting ceiling (exact copy in Step 3)

- [ ] **Step 1: Write the failing tests** in `CsvQueryImporterTest`. Reuse the file's `makeCsv()` helper. To seed imports and queries for the ceiling tests, use `CsvImport::create([...])` and `CarSearch::create([...])` with `make`, `model`, `from_year`, `to_year`, `images_per_year`, `status`, `csv_import_id` and `requested_by`, as the existing tests in that folder do.

```php
public function test_default_caps_allow_a_full_vehicle_list(): void
{
    $this->assertSame(50000, (int) config('cars-images.csv_import_max_combos'));
    $this->assertSame(250000, (int) config('cars-images.csv_import_max_projected_images'));
    $this->assertSame(25600, (int) config('cars-images.csv_import_max_upload_kb'));
    $this->assertSame(100000, (int) config('cars-images.csv_import_max_waiting'));
}

public function test_rejects_when_waiting_queries_would_exceed_the_ceiling(): void
{
    config(['cars-images.csv_import_max_waiting' => 5]);
    // seed: one import with status ImportStatus::Queued and 4 'pending' queries
    // upload: a CSV with 2 unique queries
    $this->expectException(CsvImportException::class);
    $this->expectExceptionMessage(
        '4 queries are already waiting across all imports, and this CSV adds 2. '
        .'That would go over the limit of 5 waiting queries. '
        .'Try again when the current runs have finished, or cancel an import you no longer need.'
    );
}

public function test_a_refused_upload_creates_nothing(): void
{
    // same seed and upload as above, wrapped in try/catch (CsvImportException)
    // assertSame(1, CsvImport::count()); assertSame(4, CarSearch::count());
}

public function test_paused_imports_count_as_waiting_but_cancelled_and_finished_do_not(): void
{
    config(['cars-images.csv_import_max_waiting' => 5]);
    // seed: Paused import with 3 pending; Cancelled import with 10 pending;
    //       Finished import with 10 completed; Queued import with 2 failed
    // upload 3 unique queries -> CsvImportException whose message starts with
    // '3 queries are already waiting across all imports, and this CSV adds 3.'
}

public function test_accepts_an_upload_that_lands_exactly_on_the_ceiling(): void
{
    config(['cars-images.csv_import_max_waiting' => 5]);
    // seed: Queued import with 3 pending; upload 2 unique -> succeeds, 2 new CarSearch rows
}

public function test_strips_a_utf8_byte_order_mark_from_the_header(): void
{
    $csv = $this->makeCsv("\u{FEFF}Make,Model,Year\nToyota,Corolla,1998\n");
    $result = app(CsvQueryImporter::class)->import($csv, User::factory()->create());
    $this->assertSame(1, $result->csvImport->unique_combos);
}

public function test_a_new_import_starts_queued_with_an_uploaded_event(): void
{
    // upload 2 unique queries, then:
    // assertSame(ImportStatus::Queued, $result->csvImport->fresh()->status);
    // assertSame([ImportEvent::TYPE_UPLOADED], $result->csvImport->events()->pluck('type')->all());
}
```

- [ ] **Step 2: Run the tests and confirm they fail**
  - Run: `… php artisan test --filter=CsvQueryImporterTest`
  - Expected:
    - FAIL: `test_default_caps_allow_a_full_vehicle_list` (1000 ≠ 50000)
    - FAIL: the three ceiling tests (no exception, or the wrong one)
    - FAIL: the BOM test ("Missing required columns: Make")
    - PASS: `test_a_new_import_starts_queued_with_an_uploaded_event`, because P1 delivers it. If it fails, P1 left it out: leave `status` to its column default (`queued`) and, after the transaction, call `ImportActivity::record($import, ImportEvent::TYPE_UPLOADED, "Uploaded by {$user->name}, {$n} queries waiting", user: $user)` with `$n` through `number_format()`, as the contract's activity table gives.
  - The existing `test_rejects_when_unique_combos_exceeds_max` and the projected-images tests still pass, because they set their own config.

- [ ] **Step 3: Implement**
  - **Config:** set the three defaults to the Global Constraints values. Add:
    ```php
    'csv_import_max_waiting' => env('CSV_IMPORT_MAX_WAITING', 100000),
    ```
    with a comment saying what "waiting" means and why paused counts. Rewrite the projected-images comment so its arithmetic matches the new defaults: 50,000 × 5 = 250,000, still the product of the two caps above it. Remove the ZIP-count arithmetic.
  - **Importer:**
    - Strip a leading U+FEFF from the first header cell before trimming (`preg_replace('/^\x{FEFF}/u', '', $headers[0])`).
    - After the projected-images check and before the transaction, add `private function waitingQueryCount(): int`: `pending` queries whose `csvImport` status is in `[ImportStatus::Queued, ImportStatus::Running, ImportStatus::Paused]`, as one count query.
    - If `waitingQueryCount() + $uniqueCount > (int) config('cars-images.csv_import_max_waiting')`, throw `CsvImportException` with exactly this message, each number through `number_format()`:
      `"{waiting} queries are already waiting across all imports, and this CSV adds {unique}. That would go over the limit of {max} waiting queries. Try again when the current runs have finished, or cancel an import you no longer need."`
    - Throwing inside `runImport()` already sends the rejection to the error log through `import()`'s catch, so add nothing for that.

- [ ] **Step 4: Run the tests and confirm they pass**
  - Run: `… php artisan test --filter=CsvQueryImporterTest`
  - Expected: every test PASSES.

- [ ] **Step 5: Full suite and Pint**
  - Run: `… php artisan test` and `… vendor/bin/pint --test`
  - Expected: 0 failures; Pint reports nothing to fix.

- [ ] **Step 6: Commit**

```bash
git add config/cars-images.php .env.example app/Services/Imports/CsvQueryImporter.php tests/Feature/Services/Imports/CsvQueryImporterTest.php
git commit -m "feat(imports): accept 50,000-query uploads and cap total waiting work at 100,000"
```

### Task 2: Livewire's upload limit follows the cap; upload page copy

**Files:**
- Modify: `app/Providers/AppServiceProvider.php` (`boot()`)
- Modify: `app/Filament/Resources/CsvImportResource/Pages/CreateCsvImport.php`
  - `form()`: the Callout title
  - `importLimitNote()`
  - `apiDownloadCostNote()`
- Test (create): `tests/Feature/Filament/CsvUploadLimitsTest.php`

**Interfaces:**
- Consumes: `cars-images.csv_import_max_upload_kb`, `csv_import_max_combos`, `csv_import_max_waiting`, `csv_import_default_images_per_year`, `csv_import_max_projected_images` and `bulk_run_sleep_seconds_between_queries` (kept by P1).
- Produces:
  - the runtime config value `livewire.temporary_file_upload.rules = ['required', 'file', 'max:<csv_import_max_upload_kb>']`
  - `CreateCsvImport::importLimitNote(): string` and `CreateCsvImport::apiDownloadCostNote(): string`, same names with new copy

**Why a runtime override rather than publishing `config/livewire.php`:**
- Livewire loads its config with `mergeConfigFrom`, which merges only **top-level** keys. A published file holding only `temporary_file_upload.rules` would replace the whole `temporary_file_upload` array and drop `preview_mimes`, `max_upload_time` and `cleanup`. A full published copy would freeze about 200 lines of package defaults that then drift on every Livewire upgrade.
- One `config()->set(...)` in `boot()` changes a single leaf, keeps every other default, and is computed from `csv_import_max_upload_kb`, so the two can't disagree.
- It has to be global rather than on the page. The browser posts the file to Livewire's own `/livewire/upload-file` endpoint, which never mounts `CreateCsvImport`.
- The CSV upload is the panel's only `FileUpload`, so raising the global limit affects nothing else.
- It works with `config:cache`: `boot()` runs on every request, after the cached config loads.

- [ ] **Step 1: Write the failing tests** in `CsvUploadLimitsTest` (extends `Tests\TestCase`, uses `RefreshDatabase`):

```php
public function test_livewire_temporary_upload_rule_matches_the_csv_cap(): void
{
    $this->assertSame(['required', 'file', 'max:25600'], config('livewire.temporary_file_upload.rules'));
}

public function test_the_upload_field_allows_25_mb(): void
{
    Livewire::actingAs(User::factory()->create())
        ->test(CreateCsvImport::class)
        ->assertFormFieldExists('csv_file', fn (FileUpload $field): bool => $field->getMaxSize() === 25600);
}

public function test_the_limit_note_states_the_new_caps(): void
{
    $this->assertSame(
        'Up to 50,000 unique queries per upload, max 25 MB. Rows are deduplicated by Year + Make + Model, '
        .'so the cap applies to the de-duplicated count, not the raw row count. '
        .'Uploads are refused while more than 100,000 queries are waiting across all imports.',
        CreateCsvImport::importLimitNote(),
    );
}

public function test_the_cost_note_describes_background_runs(): void
{
    $this->assertSame(
        'Searches run in the background: you can close this page and come back later. '
        .'A full 50,000-query CSV fetches up to 5 images per query — up to 250,000 images, hard-capped at 250,000. '
        .'Each query takes roughly 2–5 seconds including the 1s pause between queries, '
        .'so 1,000 queries take about 33–83 minutes and a full CSV about 28–69 hours. '
        ."Follow progress on the import's page.",
        CreateCsvImport::apiDownloadCostNote(),
    );
}
```

- [ ] **Step 2: Run the tests and confirm they fail**
  - Run: `… php artisan test --filter=CsvUploadLimitsTest`
  - Expected:
    - FAIL: the rule test (`null` ≠ the array)
    - PASS: the field test (`maxSize()` already reads the config, which is 25600 after Task 1)
    - FAIL: both note tests (old copy)
  - If Filament 5 names the field assertion differently, use its schema-component equivalent and keep the same predicate.

- [ ] **Step 3: Implement**
  - **`AppServiceProvider::boot()`:**
    ```php
    config()->set('livewire.temporary_file_upload.rules', ['required', 'file', 'max:'.(int) config('cars-images.csv_import_max_upload_kb')]);
    ```
    Add a short comment covering why it's global and why it isn't a published file.
  - **`importLimitNote()`:** append the waiting sentence, with `csv_import_max_waiting` through `number_format`.
  - **`apiDownloadCostNote()`:**
    - Add `private const ESTIMATED_SECONDS_PER_QUERY_LOW = 2;` and `private const ESTIMATED_SECONDS_PER_QUERY_HIGH = 5;`, commented as the 2026-12-23 design's unmeasured estimate, to be recalibrated after P6's full run.
    - Minutes per 1,000 queries are `(int) round(1000 * s / 60)`. Hours for a full CSV are `(int) round(maxCombos * s / 3600)`.
    - The sleep value is formatted as today (`1` → `1s`).
    - The ZIP sentence is dropped. Downloads stop being 100-image server ZIPs once P5 lands, and the Results page export is unchanged.
  - **The Callout title** in `form()` becomes `'Before you upload — how long a big CSV takes'`.

- [ ] **Step 4: Run the tests and confirm they pass**
  - Run: `… php artisan test --filter=CsvUploadLimitsTest`, then `--filter=CsvUploadFlowTest`
  - Expected: 4 PASS, then the upload-flow tests PASS unchanged.

- [ ] **Step 5: Commit**

```bash
git add app/Providers/AppServiceProvider.php app/Filament/Resources/CsvImportResource/Pages/CreateCsvImport.php tests/Feature/Filament/CsvUploadLimitsTest.php
git commit -m "feat(imports): raise Livewire's upload limit with the CSV cap and rewrite the upload notes for background runs"
```

### Task 3: Pin the API upload path

`StoreImportRequest` already reads `csv_import_max_upload_kb`, and `ImportController::store()` already turns a `CsvImportException` into a 422 on `csv_file`. This task only pins both at the new values, so expect no production code change.

**Files:**
- Test: `tests/Feature/Api/ImportTest.php` (use the file's `actingAsApiUser()` and `csvImport()` helpers from `ApiTestCase`)

**Interfaces:**
- Consumes: Task 1's ceiling message; `ApiTestCase::csvImport(?User $importer = null, array $overrides = [])`.
- Produces: nothing new.

- [ ] **Step 1: Write the tests**

```php
public function test_it_rejects_a_file_over_25_mb(): void
{
    $this->actingAsApiUser();
    $big = UploadedFile::fake()->create('big.csv', 25601, 'text/csv');
    $this->postJson('/api/v1/imports', ['csv_file' => $big])
        ->assertUnprocessable()->assertJsonValidationErrors(['csv_file']);
}

public function test_the_waiting_ceiling_is_a_422_on_the_file(): void
{
    config(['cars-images.csv_import_max_waiting' => 2]);
    $this->actingAsApiUser();
    // seed: $this->csvImport(overrides: ['status' => 'queued']) with 2 pending queries
    $csv = UploadedFile::fake()->createWithContent('q.csv', "Make,Model,Year\nKia,Rio,2010\n");
    $this->postJson('/api/v1/imports', ['csv_file' => $csv])
        ->assertUnprocessable()
        ->assertJsonPath('errors.csv_file.0', fn (string $m) => str_starts_with($m, '2 queries are already waiting'));
}
```

- [ ] **Step 2: Run the tests**
  - Run: `… php artisan test --filter=ImportTest`
  - Expected: PASS. If the 25 MB test fails, `StoreImportRequest::rules()` no longer reads the config: restore its `max:` rule from `csv_import_max_upload_kb`.

- [ ] **Step 3: Commit**

```bash
git add tests/Feature/Api/ImportTest.php
git commit -m "test(api): pin the 25 MB upload cap and the waiting-ceiling refusal on POST /imports"
```

### Task 4: A full-size import finishes within a web request

**Files:**
- Test (create): `tests/Feature/Services/Imports/LargeImportTest.php`

**Interfaces:**
- Consumes: `CsvQueryImporter::import(UploadedFile $file, User $user): CsvImportResult`.
- Produces: nothing.

- [ ] **Step 1: Write the test**

`test_a_full_vehicle_list_imports_within_thirty_seconds`:
- **Generate the file** under `sys_get_temp_dir()` (never committed). It mirrors Rob's file: 85 columns, of which `Make`, `Model`, `Year` and `Transmission` are 4, plus 81 filler columns. It has **48,000 rows** that collapse to **24,000 unique** year + make + model queries: 120 makes × 10 models × 20 years (1990–2009), each combination written twice with different transmissions. Filler cells are fixed strings long enough that the file lands between 15 MB and 25 MB.
- Wrap it in `new UploadedFile($path, 'all-vehicles.csv', 'text/csv', null, true)`.
- Then:

```php
$this->assertGreaterThan(15 * 1024 * 1024, filesize($path));
$this->assertLessThan(25 * 1024 * 1024, filesize($path));

memory_reset_peak_usage();
$before = memory_get_peak_usage(true);
$started = hrtime(true);
$result = app(CsvQueryImporter::class)->import($file, User::factory()->create());
$seconds = (hrtime(true) - $started) / 1e9;

$this->assertSame(48000, $result->csvImport->total_rows);
$this->assertSame(24000, $result->csvImport->unique_combos);
$this->assertSame(24000, CarSearch::where('csv_import_id', $result->csvImport->id)->count());
$this->assertLessThan(30, $seconds, "Import took {$seconds}s");
$this->assertLessThan(128 * 1024 * 1024, memory_get_peak_usage(true) - $before);
```

Delete the temp file in `tearDown()`.

- [ ] **Step 2: Run the test**
  - Run: `… php artisan test --filter=LargeImportTest`
  - Expected: PASS. Note the measured time; it goes in the PR description.
  - If it takes over 30 s, find out where the time goes (parsing or inserts) before changing any number. The 500-row insert chunks are the usual lever.

- [ ] **Step 3: Commit**

```bash
git add tests/Feature/Services/Imports/LargeImportTest.php
git commit -m "test(imports): a 48,000-row, 24,000-query CSV imports in under 30 seconds"
```

### Task 5: Open the PR

- [ ] **Step 1: Full suite and Pint**
  - Run: `… php artisan test` and `… vendor/bin/pint --test`
  - Expected: 0 failures, Pint clean.

- [ ] **Step 2: Push and open the PR against `main`.** The description says:
  - what changed: the caps, the waiting ceiling, the Livewire rule, the BOM fix and the notes
  - the measured time from Task 4
  - **the server steps below, as a checklist the merger ticks**

---

## Server steps (SiteGround). Do them around the merge, before Rob uploads a big file

Allan logs in to SiteGround and does these by hand. The deploy creates none of it.

- [ ] **1. PHP upload limits** (before or after the merge; harmless either way)
  1. Site Tools → **Devs → PHP Manager → PHP Variables** tab.
  2. `upload_max_filesize` → **Edit** → `32M` → **Confirm**.
  3. `post_max_size` → **Edit** → `32M` (at least as large as `upload_max_filesize`) → **Confirm**.
  4. Look at `max_execution_time`. If it is below `120`, set it to `120`, because parsing a 15.7 MB file runs inside the upload request.
  - Result: the PHP Variables list shows `upload_max_filesize 32M` and `post_max_size 32M`.

- [ ] **2. Make sure production `.env` doesn't pin the old caps** (right after the merge's deploy finishes)
  1. Connect over SSH (DEPLOYMENT.md §2.3) and `cd` to the app directory, `~/www/cars-search.artworkwebsite.com/cars-images-api` unless DEPLOYMENT.md says otherwise for your server.
  2. Run `grep -nE '^CSV_IMPORT_' .env`.
  3. For each of `CSV_IMPORT_MAX_COMBOS`, `CSV_IMPORT_MAX_PROJECTED_IMAGES` and `CSV_IMPORT_MAX_UPLOAD_KB` that shows an old value (1000 / 5000 / 5120), delete the line or set it to 50000 / 250000 / 25600 (`nano .env`). Adding `CSV_IMPORT_MAX_WAITING=100000` is optional.
  4. If you changed anything, run `php artisan config:cache` with the same PHP 8.3 binary the deploy uses (the `PHP_BIN` value from DEPLOYMENT.md §6.1; plain `php` if unset).
  - Result: `grep` shows no old values, and `config:cache` prints that the configuration was cached.

- [ ] **3. Prove a big upload gets through, without starting a run**
  1. On your own PC, make a 16 MB file that the importer will **reject on purpose** (it has no `Year` column), so nothing is queued:
     `python3 -c "import sys; sys.stdout.write('Make,Model,Note\n' + ('Toyota,Corolla,' + 'x'*300 + '\n')*52000)" > upload-test-16mb.csv`
  2. Admin panel → **CSV Imports → Upload CSV** → choose `upload-test-16mb.csv` → **Create**.
  - Result: the red "Import rejected" toast says **"Missing required columns: Year. Required: Make, Model, Year."**
    - That message means the 16 MB file passed PHP's limits and Livewire's limit and reached the importer.
    - A generic "upload failed" or a file-size error instead means step 1 or step 2 isn't in effect.
    - No import appears in the list.
  3. Check that the Upload CSV page's helper text reads "Up to 50,000 unique queries per upload, max 25 MB. …"

---

## Self-review notes

- **Spec coverage, §6.3:**
  - caps: Task 1
  - Livewire limit: Task 2
  - PHP settings: server step 1
  - waiting ceiling and message: Task 1, with copy fixed here
  - reading line by line and the timing check: Task 4
  - no duplicate-file blocking: nothing to build
- **Spec coverage, §6.8:** the four config rows are in Task 1.
- **Spec coverage, §6.9 step 2:** server step 1.
- **"New import starts queued"** (§7, P2 row): P1 delivers it. Task 1 pins it with a test.
- **The contract** names only `csv_import_max_waiting` for this phase. `waitingQueryCount()` is private, so the contract needs no addition.
