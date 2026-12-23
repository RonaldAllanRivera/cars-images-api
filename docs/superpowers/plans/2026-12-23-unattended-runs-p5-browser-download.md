# P5 Browser Download — Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Rob clicks **Download all** on an import's page, and his own browser fetches every image straight from Wikimedia, shrinks it, packs numbered ZIP parts and saves them to his PC. The server only hands out the lists and records progress.

**Architecture:**
- **Server.** `BrowserDownloadPlanner` freezes an ordered list of image ids into a `download_runs` row. It serves each part's entries (final filename, the Wikimedia URL to fetch, the CSV row) through renderless Livewire methods on `ViewCsvImport`. It records each saved part in `download_parts` and stamps the saved images as downloaded.
- **Browser.** A committed, build-free script (Alpine component plus pure helpers) and a vendored copy of `fflate` do the fetching, resizing and zipping.
- **Nothing is stored on the server**, and the server never fetches image bytes for this feature.

**Tech Stack:** Laravel 13, Filament 5.12 (Livewire 4.4, Alpine), PHPUnit 12, vanilla JS (classic script), fflate 0.8.4 (UMD, MIT), Node's built-in test runner, Playwright (headless check only).

**Spec:** [`docs/superpowers/specs/2026-12-23-unattended-runs-and-browser-downloads-design.md`](../specs/2026-12-23-unattended-runs-and-browser-downloads-design.md) §6.6, §6.7, §6.8. **Contract:** [`2026-12-23-unattended-runs-00-contract.md`](2026-12-23-unattended-runs-00-contract.md). Read both before Task 1.

## Before you start

1. P3 must be merged. Check:
   - `git fetch origin && git log origin/main --oneline | head`
   - `grep -n "download-section" resources/views/filament/import/home.blade.php`
   - `test -f app/Services/Downloads/DownloadStatusLabel.php`
   - `test -f app/Support/DisplayTime.php`

   Every check must succeed.
2. `git switch -c feat/p5-browser-download origin/main`
3. Baseline. Docker Desktop must be running (`systemctl --user start docker-desktop` if `docker info` fails):
   `docker run --rm -u "$(id -u):$(id -g)" -v "$PWD":/app -w /app cars-ci-php:8.3 php artisan test`
   Every test must pass. Call this command **`T`** below; filter with `T --filter=Name`.
4. Read these files to see what this plan builds on:
   - `app/Services/Downloads/FilenameBuilder.php` (`buildRanked`)
   - `app/Services/Downloads/BatchCsvExporter.php` (`HEADER`)
   - `app/Services/Downloads/ImageResizer.php` (1600 px, quality 82, white flatten)
   - `app/Http/Controllers/CarImageDownloadController.php` (rank within search)
   - `resources/views/filament/import/home.blade.php` (P3's `wire:poll.5s` root and the slot)
   - `app/Services/Downloads/DownloadStatusLabel.php`

## Global Constraints

- Use the contract's names exactly: tables `download_runs` / `download_parts`; `car_images.downloaded_at` / `downloaded_by`; config `download_part_size` (`CARS_DOWNLOAD_PART_SIZE`, 200) and `download_concurrency` (`CARS_DOWNLOAD_CONCURRENCY`, 3); `BrowserDownloadPlanner::start/part/recordPart/resumable`; `DownloadStatusLabel::for`.
- Activity messages are copied exactly from the contract. Numbers use `number_format` (`61,200`):
  - `Download started by {name}: {images} images in {parts} parts`
  - `Download resumed by {name} from part {part}`
  - `Download finished by {name}: {saved} saved, {failed} failed`
- Download is available **only when the import status is `ImportStatus::Finished` or `ImportStatus::Cancelled`.** Otherwise the section reads `Available when the search finishes`.
- Images with `review_status = 'rejected'` are **never** included. The page says how many were left out.
- "Only new" means never stamped (`downloaded_at IS NULL`). Images that failed before are therefore included.
- **A run's image list and part boundaries are frozen at `start()`.** Nothing that happens to the import afterwards changes what part N contains.
- **Output images:**
  - JPEG, at most `config('cars-images.download_max_width')` (1600) px wide
  - quality `config('cars-images.download_jpeg_quality') / 100` (0.82)
  - transparency flattened onto white
  - never upscaled
  - if the browser cannot decode the image, the original bytes are kept under the original extension
- **Wikimedia fetching:**
  - Use the 1920 px standard thumbnail (`1600px-` returns 400; only standard widths work).
  - Send no custom request headers (they would force a CORS preflight).
  - Fetch at most `download_concurrency` images at a time.
  - On 429, pause every worker until `Retry-After`.
- **Filenames** are stable per image: `FilenameBuilder::buildRanked(year, make, model, 'jpg', rank)`, where rank is the 1-based position among **all** images of the same search by id, as in today's single-image download. A name never repeats within one import, case-insensitively.
- ZIP parts are named `{zip_basename}-part-{NNN}-of-{MMM}.zip`. NNN and MMM are zero-padded to `max(3, digits(MMM))`. Each ZIP also holds `part-{NNN}.csv` with `BatchCsvExporter::HEADER` plus `Status` (`saved` or `failed`) and `Reason`.
- **No image or ZIP is written to the server's disk.** The Results page's 100-image ZIP and CSV export are untouched.
- Saving a part through this flow also sets `download_status = 'downloaded'`, matching what the ZIP and export paths already do.
- **Panel styling:** Filament Blade components and inline styles only. The panel ships no app Tailwind, so utility classes render as nothing.
- Every time shown on the page goes through `App\Support\DisplayTime` (P3).
- **No build step on the server.** JavaScript is committed and registered with `FilamentAsset`. The deploy's `filament:upgrade` publishes it to `public/js/app/`.
- **Browser support:** current Chrome and Edge must work. Firefox should work. Safari is not required.

## Review Focus

1. **The tab closes after a ZIP was saved but before the part was reported.** Nothing in that part is stamped. Resume starts again from that part, and the page tells Rob what to do about a second `…(1).zip` copy. Pinned in Task 4: `test_unreported_part_is_not_stamped_and_resume_starts_there`.
2. **The report of a part is sent twice** (a dropped response, then a retry). Counts are replaced, not added; images are stamped once; there is exactly one `download_finished` event. Pinned in Task 4: `test_reporting_a_part_twice_is_idempotent`.
3. **Two queries whose names differ only in case, or in characters `FilenameBuilder` replaces** (`RAV4` vs `Rav4`, `GV/GVX` vs `GV - GVX`). Windows treats these names as the same file. Every image in the import still gets a distinct filename, compared case-insensitively. Pinned in Task 2: `test_colliding_search_names_are_disambiguated_case_insensitively`.
4. **The import changes mid-download.** A reviewer rejects an image, Retry failed adds images, or Refresh from Wikimedia deletes and replaces a search's images. Part boundaries don't move. A frozen image that no longer exists is recorded as failed with `image no longer exists`. Pinned in Task 3: `test_part_boundaries_do_not_move_when_the_import_changes`; Task 4: `test_deleted_images_are_recorded_as_failed`.
5. **Wikimedia throttles Rob's IP.** It answers 429 with `Retry-After`, either as seconds or as an HTTP date. Every worker waits until then. After 4 attempts the image fails with a reason, and it comes back in "only new". Pinned in Task 5 (`backoffMs` cases) and Task 3: `test_new_mode_includes_images_that_failed_before`.

---

### Task 1: Schema, models and settings

**Files:**
- Create:
  - `database/migrations/2026_12_23_150000_create_download_runs_table.php`
  - `database/migrations/2026_12_23_150100_create_download_parts_table.php`
  - `database/migrations/2026_12_23_150200_add_downloaded_columns_to_car_images_table.php`
- Create: `app/Models/DownloadRun.php`, `app/Models/DownloadPart.php`
- Modify:
  - `app/Models/CsvImport.php`: add `downloadRuns(): HasMany`
  - `app/Models/CarImage.php`: add `downloaded_at` and `downloaded_by` to fillable; cast `downloaded_at` as datetime; add `downloader(): BelongsTo` to User via `downloaded_by`
- Modify:
  - `config/cars-images.php`: add the two keys under a `Browser download` heading
  - `.env.example`: add `CARS_DOWNLOAD_PART_SIZE=200` and `CARS_DOWNLOAD_CONCURRENCY=3`
- Test: `tests/Feature/Services/Downloads/DownloadRunModelTest.php`

**Interfaces:**
- Produces:
  - `DownloadRun` (fillable as the contract's columns):
    - casts: `image_ids` → `array`; `started_at` / `finished_at` → `datetime`
    - relations: `import()` (BelongsTo CsvImport via `csv_import_id`), `user()`, `parts()` (HasMany, ordered by `part_number`)
    - `nextPartNumber(): ?int`: the lowest of 1..`part_count` with no part row; null when all are recorded
    - `partsDone(): int`, `savedTotal(): int`, `failedTotal(): int`: sums over the parts
    - `isFinished(): bool`
  - `DownloadPart`:
    - casts: `failures` → `array`, `saved_at` → `datetime`
    - relation: `run()`
  - `CsvImport::downloadRuns()`

- [ ] **Step 1: Write the failing test**

```php
public function test_next_part_number_skips_recorded_parts_and_totals_sum(): void
{
    $run = $this->makeRun(partCount: 3); // helper: finished import, one user, image_ids [..] 
    $run->parts()->create(['part_number' => 1, 'saved_count' => 2, 'failed_count' => 1, 'failures' => [], 'saved_at' => now()]);
    $run->parts()->create(['part_number' => 3, 'saved_count' => 4, 'failed_count' => 0, 'failures' => [], 'saved_at' => now()]);

    $this->assertSame(2, $run->fresh()->nextPartNumber());
    $this->assertSame(2, $run->partsDone());
    $this->assertSame(6, $run->savedTotal());
    $this->assertSame(1, $run->failedTotal());
}

public function test_deleting_an_import_deletes_its_runs_and_parts(): void
{   // makeRun + one part; $run->import->delete(); assertDatabaseCount('download_runs', 0); assertDatabaseCount('download_parts', 0)
}

public function test_duplicate_part_number_is_rejected_by_the_unique_index(): void
{   // second create with the same part_number → expectException(QueryException::class)
}
```

- [ ] **Step 2: Run `T --filter=DownloadRunModelTest`.** Expected: FAIL (missing table or class).
- [ ] **Step 3: Implement** the migrations, models, relations and config, exactly as the contract's P5 data section specifies.
- [ ] **Step 4: Run `T --filter=DownloadRunModelTest`.** Expected: PASS.
- [ ] **Step 5: Commit:** `feat(downloads): add download runs, parts and the downloaded stamp`

---

### Task 2: Fetch URLs and filenames

**Files:**
- Create: `app/Services/Downloads/WikimediaFetchUrl.php`, `app/Services/Downloads/DownloadFilenames.php`
- Test: `tests/Feature/Services/Downloads/WikimediaFetchUrlTest.php`, `tests/Feature/Services/Downloads/DownloadFilenamesTest.php`

**Interfaces:**
- Produces:
  - `WikimediaFetchUrl::for(CarImage $image): array{fetch_url: string, original_url: string, original_extension: string}`
  - `DownloadFilenames::for(Collection $images, CsvImport $import): array<int, string>`, keyed by image id, extension always `jpg`

**`fetch_url` rule:**
1. Parse the **path** of `source_url`. Ignore its query string: imageinfo URLs carry `?utm_…`.
2. If the host is `upload.wikimedia.org`, the path matches `#^/wikipedia/commons/([0-9a-f])/([0-9a-f]{2})/([^/]+)$#`, the lower-cased extension is one of `jpg jpeg png gif webp`, and `width` is null or greater than 1920:
   `https://upload.wikimedia.org/wikipedia/commons/thumb/{a}/{ab}/{name}/1920px-{name}`. Keep `{name}` exactly as encoded in the path.
3. Otherwise use `fetch_url = source_url` unchanged. This covers svg, tif, pdf, other hosts and narrow images. SVG and TIFF thumbnails use different suffixes, so they get the original; a browser that can't decode it keeps the original bytes.
4. `original_url = source_url` unchanged, and `original_extension` = the lower-cased path extension, or `jpg` when there is none.
5. When a width is null and the image is actually narrower than 1920, the thumbnail fails with a 4xx. The browser then falls back to `original_url` (Task 5).

**Filename rule:**
- **rank:** the 1-based position of the image among **all** images of its search ordered by id. Use one query per call: `CarImage::whereIn('car_search_id', …)->orderBy('id')->get(['id', 'car_search_id'])`.
- **collisions:** load the import's searches (`id`, `make`, `model`, `from_year`) and build each base with `FilenameBuilder::build(from_year, make, model, 'jpg')`. Group the bases by `mb_strtolower`. For every search in a group larger than one, use the model `"{model} ({search_id})"` when building names.
- Each image's name is then `buildRanked(image.year, image.make, image.model', 'jpg', rank)`, where `model'` is the disambiguated model when the search collides.

- [ ] **Step 1: Write the failing tests**

```php
// WikimediaFetchUrlTest — data provider: [source_url, width, expected fetch_url, expected ext]
['https://upload.wikimedia.org/wikipedia/commons/4/47/Foo_Bar.jpg?utm_source=x', 2400,
 'https://upload.wikimedia.org/wikipedia/commons/thumb/4/47/Foo_Bar.jpg/1920px-Foo_Bar.jpg', 'jpg'],
['https://upload.wikimedia.org/wikipedia/commons/4/47/Foo.jpg', 1920, 'https://upload.wikimedia.org/wikipedia/commons/4/47/Foo.jpg', 'jpg'],
['https://upload.wikimedia.org/wikipedia/commons/4/47/Foo.PNG', null,
 'https://upload.wikimedia.org/wikipedia/commons/thumb/4/47/Foo.PNG/1920px-Foo.PNG', 'png'],
['https://upload.wikimedia.org/wikipedia/commons/4/47/Foo.svg', 5000, 'https://upload.wikimedia.org/wikipedia/commons/4/47/Foo.svg', 'svg'],
['https://upload.wikimedia.org/wikipedia/commons/4/47/Foo.tif', 5000, 'https://upload.wikimedia.org/wikipedia/commons/4/47/Foo.tif', 'tif'],
['https://example.org/a/b/Foo.jpg', 5000, 'https://example.org/a/b/Foo.jpg', 'jpg'],
['https://upload.wikimedia.org/wikipedia/commons/4/47/Caf%C3%A9.jpg', 3000,
 'https://upload.wikimedia.org/wikipedia/commons/thumb/4/47/Caf%C3%A9.jpg/1920px-Caf%C3%A9.jpg', 'jpg'],
// and: original_url is always the unchanged source_url (with its query string)

// DownloadFilenamesTest
public function test_names_rank_within_search_by_id_and_are_stable_across_calls(): void
{   // search 1997 Toyota RAV4 with images ids a<b<c; for([b, c]) → [b => '1997 Toyota RAV4 2.jpg', c => '1997 Toyota RAV4 3.jpg']
}
public function test_colliding_search_names_are_disambiguated_case_insensitively(): void
{   // searches in one import: ('Yugo','GV/GVX',1989) id=S1, ('Yugo','GV - GVX',1989) id=S2, ('Toyota','RAV4',1997), ('Toyota','Rav4',1997)
    // → '1989 Yugo GV - GVX (S1).jpg', '1989 Yugo GV - GVX (S2).jpg', '1997 Toyota RAV4 (S3).jpg', '1997 Toyota Rav4 (S4).jpg'
    // a non-colliding search keeps its plain name; all names unique by mb_strtolower
}
```

- [ ] **Step 2: Run `T --filter='WikimediaFetchUrlTest|DownloadFilenamesTest'`.** Expected: FAIL.
- [ ] **Step 3: Implement** both classes. `DownloadFilenames` gets `FilenameBuilder` injected.
- [ ] **Step 4: Run** the same filter. Expected: PASS.
- [ ] **Step 5: Commit:** `feat(downloads): build Wikimedia fetch URLs and stable per-image filenames`

---

### Task 3: Planner — preview, start and parts

**Files:**
- Create:
  - `app/Services/Downloads/BrowserDownloadPlanner.php`
  - `app/Services/Downloads/DownloadPreview.php`
  - `app/Exceptions/DownloadUnavailableException.php` (extends `RuntimeException`; the message is user-facing copy)
- Test: `tests/Feature/Services/Downloads/BrowserDownloadPlannerTest.php`

**Interfaces:**
- Consumes:
  - `ImportStatus` (P1)
  - `ImportActivity::record()` and `ImportEvent::TYPE_DOWNLOAD_STARTED` (P1/contract)
  - `WikimediaFetchUrl`, `DownloadFilenames` (Task 2)
  - `BatchCsvExporter::HEADER`
- Produces:
  - `BrowserDownloadPlanner::preview(CsvImport $import, string $mode): DownloadPreview`
  - `BrowserDownloadPlanner::start(CsvImport $import, User $user, string $mode): DownloadRun`. Throws `DownloadUnavailableException` with one of: `Available when the search finishes` / `No images to download` / `Unknown download mode`.
  - `BrowserDownloadPlanner::part(DownloadRun $run, int $partNumber): array`: `list<array{image_id:int, filename:string, fetch_url:string, original_url:string, original_extension:string, csv:array<string,string>}>`. Throws `DownloadUnavailableException('No such part')` when out of range.
  - `BrowserDownloadPlanner::zipBasename(CsvImport $import): string`
  - `DownloadPreview` (readonly): `int $images`, `int $parts`, `int $estimatedBytes`, `int $rejected`; `sizeText(): string`
  - `BrowserDownloadPlanner::ESTIMATED_BYTES_PER_IMAGE = 300_000`

**Rules:**
- **The frozen list:** the import's images (`car_search_id` in the import's searches), excluding `review_status = 'rejected'`. In mode `new`, also `downloaded_at IS NULL`. Order by `car_search_id`, then `id`. `pluck('id')` is stored as `image_ids`, with `part_size = config('cars-images.download_part_size')` and `part_count = ceil(count / part_size)`.
- **`part()`** loads the slice `array_slice(image_ids, (n-1)*size, size)` with `search` eager-loaded and returns entries **in slice order**. Ids that no longer exist are skipped (Task 4 records them).
- **The `csv` entry** maps `BatchCsvExporter::HEADER` to values, as `BatchCsvExporter::buildRows` does: Year, Make, Model, Transmission (from the search), Filename (the `.jpg` name), SourceUrl, SearchId, ImageId.
- **`zipBasename`:** take `original_filename` without its last extension, replace `/ \ : * ? " < > |` with `-`, collapse whitespace, trim, and cut at 80 characters. Use `import-{id}` when the result is empty.
- **`sizeText()`:** decimal units (1 GB = 10⁹ bytes). Values of 10 or more are rounded to whole numbers; smaller ones keep one decimal. Format: `about {size} in {parts} file(s)`, with "file" singular for one part.
- **`start()`** records `download_started` with the contract's message, `details` `['run_id' => …, 'mode' => …]` and the user.

- [ ] **Step 1: Write the failing tests** (fixtures as in `tests/Feature/Filament/ResultsPageTest.php`; import `status` set through the P1 cast)

```php
public function test_start_freezes_ordered_ids_and_excludes_rejected(): void
{   // finished import; search S1 images i1,i2(rejected),i3; search S2 image i4 (S2 id > S1 id)
    // part_size 2 via config(['cars-images.download_part_size' => 2])
    $run = $planner->start($import, $user, 'all');
    $this->assertSame([$i1->id, $i3->id, $i4->id], $run->image_ids);
    $this->assertSame([3, 2, 2], [$run->image_count, $run->part_size, $run->part_count]);
    $this->assertDatabaseHas('import_events', ['csv_import_id' => $import->id, 'type' => 'download_started',
        'message' => "Download started by {$user->name}: 3 images in 2 parts"]);
}
public function test_start_refuses_unless_finished_or_cancelled(): void   // queued, running, paused → 'Available when the search finishes'; cancelled → ok
public function test_start_refuses_when_nothing_to_download(): void       // all images stamped, mode 'new' → 'No images to download'
public function test_new_mode_includes_images_that_failed_before(): void  // i1 stamped, i3 never stamped (failed earlier) → new run ids [i3, i4]
public function test_part_returns_entries_in_frozen_order_with_filename_url_and_csv(): void
{   // part(run, 1) → image_ids [i1, i3]; entries[0]['filename'] === '1997 Toyota RAV4.jpg'; entries[1]['filename'] === '1997 Toyota RAV4 3.jpg'
    // entries[0]['csv'] === ['Year'=>'1997','Make'=>'Toyota','Model'=>'RAV4','Transmission'=>'','Filename'=>'1997 Toyota RAV4.jpg',
    //                        'SourceUrl'=>$i1->source_url,'SearchId'=>(string)$s1->id,'ImageId'=>(string)$i1->id]
}
public function test_part_boundaries_do_not_move_when_the_import_changes(): void
{   // after start: reject i3, add i5 to S1, delete i4 → part(run,1) ids [i1, i3]; part(run,2) returns [] (i4 gone); run->image_ids unchanged
}
public function test_part_out_of_range_throws(): void                     // part(run, 0) and part(run, 3)
public function test_preview_counts_and_size_text(): void
{   // 61,200 images is too many to seed: unit-check DownloadPreview directly
    $this->assertSame('about 18 GB in 306 files', (new DownloadPreview(61200, 306, 61200 * 300_000, 0))->sizeText());
    $this->assertSame('about 900 KB in 1 file', (new DownloadPreview(3, 1, 900_000, 0))->sizeText());
    $this->assertSame('about 1.5 GB in 25 files', (new DownloadPreview(5000, 25, 1_500_000_000, 0))->sizeText());
    // and preview($import,'all') on the fixture → images 3, parts 2, rejected 1
}
public function test_zip_basename(): void   // 'COMPLETE LIST = ALL VEHICLES.xlsx - sorted.csv' → 'COMPLETE LIST = ALL VEHICLES.xlsx - sorted'; 'a/b:c.csv' → 'a-b-c'; '.csv' → "import-{$id}"
```

- [ ] **Step 2: Run `T --filter=BrowserDownloadPlannerTest`.** Expected: FAIL.
- [ ] **Step 3: Implement** `preview`, `start`, `part` and `zipBasename` following the rules above. `DownloadPreview` is a plain readonly class.
- [ ] **Step 4: Run** the same filter. Expected: PASS.
- [ ] **Step 5: Commit:** `feat(downloads): plan browser download runs with frozen parts`

---

### Task 4: Planner — recording parts, resuming, finishing, and the list label

**Files:**
- Modify: `app/Services/Downloads/BrowserDownloadPlanner.php`
- Modify: `app/Services/Downloads/DownloadStatusLabel.php`. Replace the body only; the signature is P3's.
- Test: `tests/Feature/Services/Downloads/BrowserDownloadRecordTest.php`, `tests/Feature/Services/Downloads/DownloadStatusLabelTest.php`

**Interfaces:**
- Consumes: Task 3; `ImportEvent::TYPE_DOWNLOAD_RESUMED` and `TYPE_DOWNLOAD_FINISHED`.
- Produces:
  - `BrowserDownloadPlanner::recordPart(DownloadRun $run, int $partNumber, array $savedImageIds, array $failures, User $user): DownloadPart`. `$failures` is a `list<array{image_id:int, reason:string}>`. It throws `AuthorizationException` when `$user->id !== $run->user_id`, and `DownloadUnavailableException('No such part')` when out of range.
  - `BrowserDownloadPlanner::resumable(CsvImport $import, User $user): ?DownloadRun`: that user's latest run of the import with `finished_at` null.
  - `BrowserDownloadPlanner::markResumed(DownloadRun $run, User $user): int`: returns `nextPartNumber()` and records `download_resumed`.
  - `DownloadStatusLabel::for(CsvImport $import): string`: based on the latest run of the import (any user): `–` when there is none; `Done ✓` when it is finished; otherwise `part {partsDone}/{part_count}`.

**`recordPart` rules:**
- Only ids in that part's slice count; anything else is ignored.
- `failed_count` = the reported failures plus the slice ids that no longer exist in `car_images`. The missing ones are added to `failures` with the reason `image no longer exists`. Reasons are truncated to 200 characters.
- Upsert on (`download_run_id`, `part_number`). A repeated report replaces the counts and failures, and updates `saved_at`.
- Stamp the saved ids: `downloaded_at = now()`, `downloaded_by = user`, `download_status = 'downloaded'`.
- When `nextPartNumber()` becomes null and `finished_at` is null: set `finished_at` and record `download_finished` with `savedTotal()` and `failedTotal()`. This happens once per run.
- Wrap it all in one DB transaction.

- [ ] **Step 1: Write the failing tests**

```php
public function test_record_part_stamps_saved_images_and_counts_failures(): void
{   // run over [i1,i3,i4], part_size 2; recordPart(run,1,[i1],[['image_id'=>i3,'reason'=>'HTTP 404']],$user)
    // i1: downloaded_at not null, downloaded_by user, download_status 'downloaded'; i3 downloaded_at null
    // part row: saved_count 1, failed_count 1, failures [['image_id'=>i3,'reason'=>'HTTP 404']]
}
public function test_ids_outside_the_part_are_ignored(): void             // recordPart(run,1,[i4],[],$user) → i4 not stamped, saved_count 0
public function test_reporting_a_part_twice_is_idempotent(): void
{   // record part 1 then part 2 → one 'download_finished' event "… 2 saved, 1 failed"; record part 2 again → still one event, totals unchanged
}
public function test_deleted_images_are_recorded_as_failed(): void       // delete i4, recordPart(run,2,[],[],$user) → failed_count 1, failures [['image_id'=>i4,'reason'=>'image no longer exists']]
public function test_unreported_part_is_not_stamped_and_resume_starts_there(): void
{   // record part 1 only; resumable(import,user)->id === run->id; markResumed → 2; event 'Download resumed by {name} from part 2'; i4 not stamped
}
public function test_another_user_cannot_record_or_resume(): void        // recordPart by other user → AuthorizationException; resumable(import, other) → null
// DownloadStatusLabelTest
public function test_label_reflects_the_latest_run(): void               // none → '–'; 1 of 2 parts → 'part 1/2'; finished → 'Done ✓'
```

- [ ] **Step 2: Run `T --filter='BrowserDownloadRecordTest|DownloadStatusLabelTest|CsvImportResourceTest'`.** Expected: the new tests FAIL. P3's `test_list_download_column_is_a_dash_until_p5` still passes.
- [ ] **Step 3: Implement** `recordPart`, `resumable`, `markResumed`, and the new body of `DownloadStatusLabel::for`.
- [ ] **Step 4: Run** the same filter. Expected: PASS.
- [ ] **Step 5: Commit:** `feat(downloads): record saved parts, resume runs and label download state`

---

### Task 5: The browser script, the vendored ZIP library, and asset registration

**Files:**
- Create:
  - `resources/js/vendor/fflate-0.8.4.umd.js` (verbatim `package/umd/index.js` from `npm pack fflate@0.8.4`)
  - `resources/js/vendor/fflate-LICENSE.txt` (verbatim `package/LICENSE`)
- Create: `resources/js/filament/browser-download.js` (a classic script; no `import`/`export`)
- Create: `tests/js/browser-download.test.mjs`
- Modify:
  - `app/Providers/AppServiceProvider.php`: `boot()` registers the assets
  - `.gitignore`: add `/public/js/app`, since the published copies are regenerated by `filament:upgrade`
  - `.github/workflows/ci-cd.yml`: in the test job, after PHPUnit, add the step `node --test tests/js/` (Node is preinstalled on GitHub's Ubuntu runners)
- Test: `tests/Feature/Filament/BrowserDownloadAssetsTest.php`

**Why fflate:**
- **MIT**, and it ships a **UMD build** that defines the global `fflate`, so it works as a committed classic script with no bundler.
- `zipSync(files, { level: 0 })` stores the files without compression. That is right for JPEGs, which don't compress further, and cheap on CPU.
- A part (~200 images, ~60 MB) is assembled in memory anyway to become one Blob for saving, so client-zip's streaming wouldn't help. client-zip is also ESM-only, which needs module loading.
- JSZip is several times larger and dual-licensed with GPL.

**Interfaces:**
- Consumes (via Alpine `$wire`, Task 6):
  - `startBrowserDownload(mode)`
  - `resumeBrowserDownload()`
  - `browserDownloadPart(runId, n)`
  - `reportBrowserDownloadPart(runId, n, savedIds, failures)`
- Produces:
  - **`window.CarsBrowserDownloadHelpers`** (pure, tested in Node):
    - `partFileName(base: string, n: number, m: number): string`
    - `backoffMs(attempt: number, retryAfter: string|null, nowMs: number): number`: when `retryAfter` is integer seconds or an HTTP date, use that delay; otherwise `2000 * 2 ** (attempt - 1)`. Cap at 120000.
    - `csvLine(fields: string[]): string`: quotes a field containing `,`, `"`, CR or LF, doubling `"`, as `fputcsv` does; ends with `\n`.
    - `targetSize(w, h, maxWidth): {w, h}`: never upscales; `h = Math.round(h * maxWidth / w)`.
    - `fallbackName(filename, ext): string`: swaps the trailing `.jpg` for `.{ext}`.
    - `timeLeftText(seconds: number|null): string`: copies P3's meter wording: `about {n} h left` (≥ 60 min, rounded to the nearest hour), `about {n} min left` (1–59 min), `less than a minute left`, `estimating time left…` (null).
  - **The Alpine component `carsBrowserDownload(config)`**, registered on `alpine:init` with `Alpine.data`. `config` comes from Task 6.

**Script behaviour** (the algorithm the tests don't determine):
- **`run(mode | 'resume')`:**
  1. Call `start…` or `resume…` and keep the returned run.
  2. For each part from `next_part` to `part_count`, while not stopped: fetch the entries, process them, build the ZIP, save it, report it.
- **Processing a part:** a pool of `concurrency` workers takes entries in order. Each worker tries `fetch_url`:
  - **Success:** decode with `createImageBitmap(blob)`; draw onto a canvas (`OffscreenCanvas` when available, otherwise a `<canvas>`) filled white at `targetSize(…, maxWidth)`; encode JPEG at `jpegQuality`.
  - **Decode or encode failure:** keep the original bytes, with `fallbackName(filename, original_extension)` and Reason `kept original (could not resize)`.
  - **429 / 503:** set a shared `pausedUntil = now + backoffMs(…)` that every worker waits on.
  - **Other 5xx or a network error:** wait `backoffMs`.
  - **Give-up:** after 4 attempts, the image fails with Reason `gave up after 4 attempts (HTTP {status})` or `… (network error)`.
  - **A non-429 4xx on the thumbnail URL:** retry once with `original_url` (fresh attempts). Any other 4xx fails with `HTTP {status}`.
  - Use `fetch(url, { mode: 'cors', credentials: 'omit' })` with **no headers**.
- **Building the ZIP:** files go in entry order, then `part-{NNN}.csv`. The CSV is the header plus one row per entry: `csv` values with `Filename` updated to the saved name, then `Status`, then `Reason`. Build with `fflate.zipSync(files, { level: 0 })`.
- **Saving:** a `Blob` → `URL.createObjectURL` → a hidden `<a download="{partFileName}">` → click → revoke after 60 s.
- **Reporting:** report after saving, retrying the report up to 3 times (1 s, 3 s, 9 s). If it still fails, stop with `Couldn't record part {n}. Resume download will fetch it again.`
- **Controls:**
  - **Pause:** no new fetches start; in-flight ones finish. **Resume** continues the same part.
  - **Stop:** abort the current part without reporting it.
  - While running, `beforeunload` asks the browser to confirm leaving.
- **Meter text (exact):** `Part {x} of {m} · {done} / {total} images · {failed} failed · {rate} images/min · {timeLeftText}`.
  - `rate` is completions in the last 60 s.
  - `timeLeftText` uses `remaining / (rate / 60)`, or null when the rate is 0.
  - Numbers use `toLocaleString('en-US')`.
- **When done:** `Done: {saved} saved, {failed} failed. The files are in your Downloads folder.`

**Registration** (`AppServiceProvider::boot`):
- `FilamentAsset::register([Js::make('fflate', resource_path('js/vendor/fflate-0.8.4.umd.js')), Js::make('browser-download', resource_path('js/filament/browser-download.js'))])`. Both load on every panel page (≈ 35 KB, cached by the browser). That is deliberate: they're then present before Alpine starts, which `Alpine.data` registration needs.
- `FilamentAsset::appVersion(substr(md5_file(resource_path('js/filament/browser-download.js')).md5_file(resource_path('js/vendor/fflate-0.8.4.umd.js')), 0, 12))`, so a changed script busts browser caches. Otherwise the version would be Filament's.

- [ ] **Step 1: Vendor fflate.** In the session scratch dir:
  - `npm pack fflate@0.8.4 && tar -xzf fflate-0.8.4.tgz package/umd/index.js package/LICENSE`
  - copy the two files to the paths above, unmodified
- [ ] **Step 2: Write the failing Node tests** (`tests/js/browser-download.test.mjs`). Load both scripts with `node:vm` into a sandbox `{ window: sandbox, self: sandbox, globalThis: sandbox }` and with no `document`. The script must guard its `alpine:init` listener with `typeof document !== 'undefined'`.

```js
test('fflate UMD exposes zipSync that stores', () => { const z = sb.fflate.zipSync({ 'a.txt': sb.fflate.strToU8('hi') }, { level: 0 }); assert.deepEqual([...z.slice(0, 4)], [0x50, 0x4b, 0x03, 0x04]) })
test('partFileName pads', () => { assert.equal(h.partFileName('Cars', 1, 306), 'Cars-part-001-of-306.zip'); assert.equal(h.partFileName('Cars', 7, 1200), 'Cars-part-0007-of-1200.zip') })
test('backoffMs honours Retry-After seconds and dates, else doubles, capped', () => {
  assert.equal(h.backoffMs(1, '30', 0), 30000); assert.equal(h.backoffMs(1, new Date(90000).toUTCString(), 0), 90000)
  assert.equal(h.backoffMs(1, null, 0), 2000); assert.equal(h.backoffMs(3, null, 0), 8000); assert.equal(h.backoffMs(9, null, 0), 120000)
  assert.equal(h.backoffMs(1, '9999', 0), 120000) })
test('csvLine quotes like fputcsv', () => { assert.equal(h.csvLine(['a', 'b,c', 'd"e', '']), 'a,"b,c","d""e",\n') })
test('targetSize never upscales', () => { assert.deepEqual(h.targetSize(2400, 1600, 1600), { w: 1600, h: 1067 }); assert.deepEqual(h.targetSize(800, 600, 1600), { w: 800, h: 600 }) })
test('fallbackName and timeLeftText', () => { assert.equal(h.fallbackName('1997 Toyota RAV4 2.jpg', 'tif'), '1997 Toyota RAV4 2.tif'); assert.equal(h.timeLeftText(null), 'estimating time left…'); assert.equal(h.timeLeftText(30), 'less than a minute left'); assert.equal(h.timeLeftText(59 * 60), 'about 59 min left'); assert.equal(h.timeLeftText(9 * 3600 + 20 * 60), 'about 9 h left') })
```

- [ ] **Step 3: Run `node --test tests/js/`.** Expected: FAIL (the helpers are missing; the fflate test passes).
- [ ] **Step 4: Implement** `browser-download.js`: the helpers first, then the Alpine component as specified above.
- [ ] **Step 5: Run `node --test tests/js/`.** Expected: PASS.
- [ ] **Step 6: Write the failing PHP test, then register the assets**

```php
public function test_download_scripts_are_registered_with_a_content_version(): void
{
    $src = FilamentAsset::getScriptSrc('browser-download');
    $this->assertStringContainsString('/js/app/browser-download.js?v=', $src);
    $this->assertStringContainsString('/js/app/fflate.js', FilamentAsset::getScriptSrc('fflate'));
}
```

  Run `T --filter=BrowserDownloadAssetsTest` (expect FAIL), implement the registration, run again (expect PASS). Then run `docker run … cars-ci-php:8.3 php artisan filament:assets` and confirm `public/js/app/browser-download.js` exists and `git status` doesn't list it.
- [ ] **Step 7: Commit:** `feat(downloads): add the in-browser downloader and vendored fflate`

---

### Task 6: The Download section and its Livewire methods

**Files:**
- Create:
  - `app/Filament/Resources/CsvImportResource/Pages/Concerns/HandlesBrowserDownload.php` (a trait)
  - `app/Services/Downloads/DownloadSectionData.php`
  - `resources/views/filament/import/download-section.blade.php`
- Modify: `app/Filament/Resources/CsvImportResource/Pages/ViewCsvImport.php`: `use HandlesBrowserDownload;`, nothing else
- Test: `tests/Feature/Filament/ImportDownloadSectionTest.php`

**Interfaces:**
- Consumes:
  - Tasks 3–5
  - `DisplayTime::moment()` and `DisplayTime::ago()` (P3)
  - P3's slot `@includeIf('filament.import.download-section', ['import' => $record])` inside the `wire:poll.5s` root
- Produces:
  - **The trait's methods** on `ViewCsvImport`. All are `#[Livewire\Attributes\Renderless]` and return arrays; on failure they return `['error' => string]` instead of throwing:
    - `startBrowserDownload(string $mode): array` and `resumeBrowserDownload(): array`. Both return `run_id, part_count, image_count, next_part, zip_basename, concurrency, max_width, jpeg_quality, saved_total, failed_total`.
    - `browserDownloadPart(int $runId, int $partNumber): array` → `['part_number' => n, 'entries' => [...]]`
    - `reportBrowserDownloadPart(int $runId, int $partNumber, array $savedImageIds, array $failures): array` → `parts_done, part_count, saved_total, failed_total, finished`
    - The run must belong to `$this->record` **and** to `auth()->user()`. Otherwise: `['error' => 'This download belongs to someone else.']`. A missing run gives `['error' => 'Download not found.']`.
  - **`DownloadSectionData::for(CsvImport $import, User $viewer): array`.** Keys:
    - `available` (bool)
    - `message` (?string: `Available when the search finishes` / `No images to download`)
    - `summaryText`: `{images} images · {sizeText}`, plus ` · {rejected} rejected images left out` when there are any
    - `newCount` (int)
    - `resumable` (`?array{part:int, parts:int}` for the viewer)
    - `serverProgressText` (?string)
    - `alpineConfig` (array: `maxWidth`, `jpegQuality`, `concurrency`, `importId`)

**`serverProgressText` copy** (from the latest run, any user; null when there is none):
- Unfinished: `Downloading: {name} · {partsDone} of {parts} parts saved · last part saved {DisplayTime::moment(last saved_at)} · {failed} images failed`. When no part is saved yet, the text ends at `… 0 of {parts} parts saved`.
- Finished: `Last download: finished by {name} {DisplayTime::moment(finished_at)} · {saved} saved, {failed} failed`.

**View layout** (an `x-filament::section` headed `Download`):
1. **Not available:** the message only.
2. **Available:**
   - **(a)** `summaryText`.
   - **(b)** The server progress line, outside `wire:ignore`, so the 5-second poll refreshes it.
   - **(c)** One element: `<div wire:key="download-{{ $available ? 'ready' : 'waiting' }}" wire:ignore x-data="carsBrowserDownload(@js($alpineConfig))">`. The key only changes when availability does, which can't happen during a run, so a run's state survives every poll. It holds:
     - the buttons `Download all`, then `Resume download (part {n} of {m})` when `resumable`, then `Download only new images ({newCount})` when `0 < newCount < images`
     - the note `Keep this tab open while the download runs. Your browser may ask once to allow multiple downloads — choose Allow.`
     - while resuming: `If you see two copies of part {n} — one ending “(1).zip” — keep the “(1)” copy and delete the other; it may be incomplete.`
     - the meter and Pause / Resume / Stop

- [ ] **Step 1: Write the failing tests** (`Livewire::actingAs($user)->test(ViewCsvImport::class, ['record' => $import->getRouteKey()])`; call methods through `->instance()`, as P3's tests read `homeData()`)

```php
public function test_running_import_shows_available_when_finished(): void      // status running → assertSee('Available when the search finishes') ->assertDontSee('Download all')
public function test_finished_import_shows_summary_and_buttons(): void
{   // 3 images, 1 rejected → assertSee('3 images · about 900 KB in 1 file · 1 rejected images left out')->assertSee('Download all')
}
public function test_start_part_report_round_trip_through_the_page(): void
{   $page = …->instance();
    $start = $page->startBrowserDownload('all');
    $this->assertSame(['run_id','part_count','image_count','next_part','zip_basename','concurrency','max_width','jpeg_quality','saved_total','failed_total'], array_keys($start));
    $this->assertSame([1, 1600, 0.82, 3], [$start['next_part'], $start['max_width'], $start['jpeg_quality'], $start['concurrency']]);
    $part = $page->browserDownloadPart($start['run_id'], 1);
    $done = $page->reportBrowserDownloadPart($start['run_id'], 1, array_column($part['entries'], 'image_id'), []);
    $this->assertTrue($done['finished']);
}
public function test_other_users_run_is_refused(): void   // run started by A; page as B → browserDownloadPart(...) === ['error' => 'This download belongs to someone else.']; report likewise; nothing stamped
public function test_run_of_another_import_is_refused(): void  // run of import X used on import Y's page → ['error' => 'Download not found.']
public function test_server_progress_line_shows_for_other_viewers(): void   // A records part 1 of 2 → page as B assertSee('Downloading: A · 1 of 2 parts saved')
public function test_cancelled_import_with_images_is_available(): void
```

- [ ] **Step 2: Run `T --filter=ImportDownloadSectionTest`.** Expected: FAIL.
- [ ] **Step 3: Implement** `DownloadSectionData`, the trait and the view. The view calls `app(DownloadSectionData::class)->for($import, auth()->user())` once at its top. It does not reach for `$this`, because the slot is rendered inside a schema view component.
- [ ] **Step 4: Run** `T --filter='ImportDownloadSectionTest|ImportHomePageTest'`. Expected: PASS. P3's home page tests are still green.
- [ ] **Step 5: Commit:** `feat(downloads): add the Download section to the import page`

---

### Task 7: Headless browser check, full verification and PR

**Files:**
- Create: `database/seeders/BrowserDownloadCheckSeeder.php`. It refuses to run unless `app()->environment('local')`.
- Create: `scripts/browser-download-check.mjs`

**The seeder** (local Docker stack, `docker compose up -d`, app on `http://localhost:8080`):
- **User:** named `Download Check`, `download-check@example.test` / `download-check`.
- **Import:** a **finished** import named `download check.csv` with:
  - **S1** `1997 Toyota RAV4`: images
    - `Big.jpg` (width 2400)
    - `Alpha.png` (width 800)
    - `Missing.jpg` (width 2400)
  - **S2** `1989 Yugo GV/GVX` and **S3** `1989 Yugo GV - GVX`: one image each
- **Image URLs:** every `source_url` is under `https://upload.wikimedia.org/wikipedia/commons/a/ab/…`.
- **Fixtures,** written with GD to `storage/app/browser-download-check/`:
  - `big.jpg` (1920×1280, solid blue)
  - `alpha.png` (800×600, top-left pixel fully transparent)
  - `small.jpg` (640×480)
- **Output:** it prints the import id.

**The script.** Use Node with the Playwright package from the MCP's npx cache (`PLAYWRIGHT_PATH=~/.npm/_npx/<hash>/node_modules/playwright`), as the repo memory notes: `chromium.launch({ headless: true, executablePath: '/opt/google/chrome/chrome' })`, `acceptDownloads: true`. Run it with `CARS_DOWNLOAD_PART_SIZE=3` in the local `.env` (then `php artisan config:clear`), so the 5 images make 2 parts.

It stubs Wikimedia with `page.route('https://upload.wikimedia.org/**')`. Every response carries `access-control-allow-origin: *`:
- `…/thumb/…/Big.jpg/1920px-Big.jpg` → `big.jpg`
- `…/Alpha.png` → `alpha.png`
- `…/thumb/…/Missing.jpg/1920px-Missing.jpg` → 404 and the original → 404
- S2 and S3 → `small.jpg`
- the first request for S2's image → 429 with `Retry-After: 2`

It logs in, opens the import page, clicks **Download all**, and waits for 2 `download` events.

**Assertions** (the script exits non-zero on the first failure):
1. The saved names are `download check-part-001-of-002.zip` and `download check-part-002-of-002.zip`.
2. Part 1 entries (from `unzip -Z1`) are `1997 Toyota RAV4.jpg`, `1997 Toyota RAV4 2.jpg` and `part-001.csv`. `Missing` is absent.
3. `1997 Toyota RAV4.jpg` is 1600 px wide, read from the JPEG SOF0/SOF2 marker in Node.
4. Run `docker compose exec app php -r` with GD on `1997 Toyota RAV4 2.jpg`: the top-left pixel has R, G and B all ≥ 250 (flattened onto white), and the width is 800 (not upscaled).
5. `part-001.csv` has 3 data rows with Status `saved, saved, failed`, and the failed row's Reason is `HTTP 404`.
6. Part 2's two Yugo filenames differ and both end ` (S{id}).jpg`. The S2 image is saved despite the 429.
7. Through `docker compose exec app php artisan tinker --execute=…`:
   - 2 `download_parts` rows
   - 4 images with `downloaded_at` set, and `Missing.jpg` without
   - one `download_finished` event with the message `Download finished by Download Check: 4 saved, 1 failed`
8. The Imports list shows `Done ✓` for the import, and the page now offers `Download only new images (1)`.

**Steps:**
- [ ] **Step 1:** Write the seeder and the script.
- [ ] **Step 2:** Run the seeder (`docker compose exec app php artisan db:seed --class=BrowserDownloadCheckSeeder`), then `PLAYWRIGHT_PATH=… node scripts/browser-download-check.mjs <import-id>`. Expected: `all 8 checks passed`.
- [ ] **Step 3:** Full verification:
  - `T` → all green (baseline plus this plan's tests)
  - `docker run … cars-ci-php:8.3 vendor/bin/pint --test` → pass
  - `node --test tests/js/` → pass
  - `cd mobile && npx jest` → unchanged (182)
- [ ] **Step 4:** Restore the local `.env` (remove `CARS_DOWNLOAD_PART_SIZE`). Commit: `test(downloads): add a headless browser check for the download flow`.
- [ ] **Step 5:** Push `feat/p5-browser-download` and open a PR to `main`. In its body:
  - the eight checks and their result
  - "No server steps: the deploy's `filament:upgrade` publishes `public/js/app/*.js`."
  - after-merge smoke test: open any finished import's page in production, confirm the DevTools network tab shows `/js/app/browser-download.js` with status 200, and download one small import end to end

  Do not merge; Allan merges.

---

## Self-review (done while writing)

- **Spec coverage:**

  | Spec item | Task |
  |---|---|
  | §6.6 when available | 3 (start rules), 6 (view) |
  | which images | 3 |
  | pre-start summary | 3 (`sizeText`), 6 |
  | frozen run | 3 |
  | part entries | 2, 3 |
  | browser fetch, retry, shrink, zip, save, report | 5 |
  | server log and stamping | 4 |
  | part size | 1, 3 |
  | resume and `(1)` note | 4, 6 |
  | only new | 3 |
  | in-tab and other-viewer meters | 5, 6 |
  | honest limit (no deletion detection) | by design |
  | JavaScript and browser support | 5 |
  | unchanged Results exports | Global Constraints |
  | §6.7 storage | 1 |
  | §6.8 settings | 1 |
  | activity messages | 3, 4 |
  | Imports-list label | 4 |

- **Names:** `recordPart`, `resumable`, `markResumed`, `DownloadPreview`, `DownloadSectionData` and `WikimediaFetchUrl` are used identically in every task. The `$wire` method names match between Tasks 5 and 6.
- **Proportion:** code blocks are tests and assertions; bodies are left to the implementer, except the fetch-URL and filename rules and the script algorithm, which the tests alone don't determine.
