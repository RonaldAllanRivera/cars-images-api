# P6 Rollout and Docs Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Bring the docs in line with P1–P5, remove the job classes that were never used, and roll the system out on production. First a small import end to end, then Rob's full vehicle list.

**Architecture:** There's no new feature here. Tasks 1–5 are one PR: a code deletion plus docs. Task 6 is a manual runbook on production; it doesn't depend on that PR, because P1–P5 are already deployed. Task 7 is a small follow-up PR, made only if the full run's measured speed falls outside the estimate the upload page shows.

**Tech Stack:** Markdown docs, Laravel 13, SiteGround Site Tools, Chrome.

**Spec:** [`docs/superpowers/specs/2026-12-23-unattended-runs-and-browser-downloads-design.md`](../specs/2026-12-23-unattended-runs-and-browser-downloads-design.md), sections 6.9, 7 (P6 row) and 14. Names follow [`2026-12-23-unattended-runs-00-contract.md`](2026-12-23-unattended-runs-00-contract.md).

## Before you start

- **P2, P3, P4 and P5 must be merged** (P1 before them).
  - Check: `git fetch origin && git log origin/main --oneline | head -20` shows their merge commits.
  - Check: the latest `ci-cd.yml` run on `main` is green, including **Deploy to SiteGround**: `gh run list --workflow ci-cd.yml --branch main --limit 1`.
- **PR #3 must be merged** ("docs: bring PLAN.md and the README back in line with the code").
  - It rewrote PLAN.md §12, including the "Still open" list that Task 2 edits, and refreshed the README.
  - If it's still open, merge it first. If you can't, Task 2 edits whatever §12 structure is on `main`, with the same intent.
- **Branch:** `git switch -c docs/p6-rollout origin/main`
- **Tests run in Docker.** Host PHP has no `pdo_sqlite`:
  `docker run --rm -u "$(id -u):$(id -g)" -v "$PWD":/app -w /app cars-ci-php:8.3 php artisan test`
  - If `docker info` fails, run `systemctl --user start docker-desktop`.
  - Mobile: `cd mobile && npx jest`.
  - Below, `…` stands for the `docker run … cars-ci-php:8.3` prefix.
- **Read the merged code first, not the spec.** Settings, copy and screen names below come from the contract. Where P1–P5 shipped something different, the code on `main` wins: document what is there.
- **One value only Allan knows:** the timezone that times should display in (`CARS_DISPLAY_TIMEZONE`, for example `Asia/Manila`). Ask him before Task 4 and Task 6 A3.

## Global Constraints

- **New settings, with the defaults from the contract:**
  - `CARS_RUNNER_MAX_SECONDS` 50
  - `CARS_RUNNER_LOCK_EXTRA_SECONDS` 300
  - `CARS_RUNNER_STALE_CLAIM_MINUTES` 5
  - `CARS_RUNNER_STALE_MINUTES` 10
  - `CARS_REUSE_DAYS` 30
  - `CARS_BLOCK_DEFAULT_MINUTES` 15
  - `CARS_BLOCK_ALERT_HOURS` 3
  - `CARS_ADMIN_ALERT_EMAIL` (none)
  - `CARS_DOWNLOAD_PART_SIZE` 200
  - `CARS_DOWNLOAD_CONCURRENCY` 3
  - `CSV_IMPORT_MAX_WAITING` 100000
  - `CARS_DISPLAY_TIMEZONE` `UTC`. This is `cars-images.display_timezone`, read by `App\Support\DisplayTime`, added by P3.
- **Changed defaults:** `CSV_IMPORT_MAX_COMBOS` 50000, `CSV_IMPORT_MAX_PROJECTED_IMAGES` 250000, `CSV_IMPORT_MAX_UPLOAD_KB` 25600.
- **Removed by P1:** `CARS_BULK_RUN_MAX_QUERIES`, `CARS_BULK_RUN_MAX_SECONDS` and the auto-chunk setting. Confirm on `main` with `grep -n "bulk_run_" config/cars-images.php`; only `bulk_run_sleep_seconds_between_queries` should remain.
- **The trigger is a SiteGround cron job** that Allan creates and deletes himself (spec §5). Deleting it stops all background runs.
- **No ZIPs or images are stored on the hosting.** Downloads are built in Rob's browser.
- **Full list expectations** (`sample/COMPLETE LIST = ALL VEHICLES.xlsx - sorted.csv`, 15.7 MB): **47,523 rows → 23,994 unique queries, 23,529 duplicates skipped, 0 invalid rows**, at most 119,970 images.
- **Small samples:**
  - `sample/100.csv`: 100 rows → **58** unique queries
  - `sample/COMPLETE LIST = ALL VEHICLES - Test - Small.csv`: 9 rows → **3** unique queries
- Never paste `MAIL_PASSWORD` or any other secret into a doc, PR, commit or chat.

## Review Focus

Each item below has its check in the Task 6 runbook.

1. **The cron job runs a PHP binary other than 8.3.** SiteGround's default CLI `php` can be a different version, so the runner fails every minute and the stall banner appears. Check: A2 confirms the heartbeat ("Background runner: last ran … ago") within two intervals.
2. **`.env` was edited but `config:cache` wasn't re-run.** The new settings are then silently ignored. Check: A3 ends with `config:cache` and reads the values back with `php artisan config:show cars-images`.
3. **Finish emails land in spam or never send.** The bell still works, so this is easy to miss. Check: A4 sends a test mail, and B4 checks the inbox *and* the spam folder.
4. **Chrome blocks the second automatic download.** Only part 1 lands, and Rob thinks the download stalled. Check: B5 says to click "Allow" on Chrome's "This site is trying to download multiple files" prompt, and to confirm part 2 arrives.
5. **`CARS_DISPLAY_TIMEZONE` is left at `UTC`.** Activity times and emails are then hours off Allan's and Rob's clocks, which reads as "the log is wrong". Check: A3 sets it, and B2 compares an activity time with the wall clock.

---

### Task 1: Remove the job classes nothing ever dispatched

**Files:**
- Delete (only if Step 1 finds no references): `app/Jobs/RunCarSearchJob.php`, `app/Jobs/FetchWikimediaCarImagesForYearJob.php`, `app/Jobs/DownloadCarImagesJob.php`

**Interfaces:**
- Consumes: nothing.
- Produces: nothing. PLAN.md and README stop mentioning `app/Jobs/` (Tasks 2 and 3).

- [ ] **Step 1: Prove they're unused**
  - Run: `grep -rnE "RunCarSearchJob|FetchWikimediaCarImagesForYearJob|DownloadCarImagesJob" --include=*.php app routes tests database config bootstrap | grep -v "^app/Jobs/"`
  - Expected: no output. On 2026-12-23 the only references were the three files referring to each other.
  - **If anything prints,** keep the files, skip to Step 4, and note in the PR which code still uses them.

- [ ] **Step 2: Delete them**
  - Run: `git rm app/Jobs/RunCarSearchJob.php app/Jobs/FetchWikimediaCarImagesForYearJob.php app/Jobs/DownloadCarImagesJob.php`
  - If `app/Jobs/` is now empty, git drops the folder.

- [ ] **Step 3: Run the suite**
  - Run: `… php artisan test`, then `… vendor/bin/pint --test`
  - Expected: 0 failures; Pint clean.

- [ ] **Step 4: Commit**

```bash
git commit -m "chore: remove the queue job classes nothing ever dispatched; the cron runner replaced them"
```

### Task 2: PLAN.md matches what shipped

**Files:**
- Modify: `PLAN.md`: §11 Phase 3, §12 (Phase 3, Phase 5 and Phase 6 status, "Shipped outside the original phases", "Still open"), and the dated line at the top of §12.

**Interfaces:**
- Consumes: the merged code. Read `config/cars-images.php`, `routes/console.php`, `app/Services/Runner/`, `app/Services/Downloads/BrowserDownloadPlanner.php` and `app/Notifications/` before writing.
- Produces: nothing.

- [ ] **Step 1: Make the edits** (spec §14). State facts that hold in the code; don't paste the spec.
  - **§11 Phase 3:** add one line saying it was superseded by the cron runner, and that the scaffolded jobs were removed (or kept, if Task 1 found references).
  - **§12 dated line:** today's date, the `main` short SHA, and the test counts from Step 2.
  - **§12 Phase 3, rewrite:** a SiteGround cron job runs `schedule:run` → `cars:run-pending`. It works through one import at a time, oldest first, with a lock, claims, stale-claim recovery, a pause on a Wikimedia block, reuse of results up to `CARS_REUSE_DAYS` old, and a heartbeat. Imports have statuses (queued/running/paused/cancelled/finished). The panel and the API's `run-chunk` queue work; they no longer run it.
  - **§12 Phase 5, rewrite:**
    - "Download all" builds ZIP parts in the user's browser (1920 px from Wikimedia, shrunk to 1600 px, `CARS_DOWNLOAD_PART_SIZE` per part, rejected images left out), with resume and "only new".
    - **Nothing is written to the `cars` disk, by design**, which replaces the old "not done" note.
    - The Results page's 100-image ZIP and CSV export are unchanged.
  - **§12 Phase 6:** add the bell and email notifications, the runner banner, the stall and long-block alerts, and the import home page with its activity log. Update the test counts.
  - **"Shipped outside the original phases":** add "Unattended runs, big uploads and browser downloads (2026-12)", linking the spec.
  - **"Still open":**
    - remove "Run bulk search and bulk download on a queue worker"
    - remove "Save downloads and exports to the `cars` disk"
    - keep "Build the Android APK from a tagged release" and "AI-assisted filtering"
    - add "Mobile app screens for import status and downloads" and "Move the mobile web app from Netlify to SiteGround" (spec §11)

- [ ] **Step 2: Get the test counts**
  - Run: `… php artisan test | tail -3` and `cd mobile && npx jest 2>&1 | tail -5`
  - Expected: both green. Put the counts into the dated line and Phase 6.

- [ ] **Step 3: Verify that no stale claims remain**
  - Run: `grep -nE "queue worker|Not wired|nothing writes to the .cars. disk|no worker or cron" PLAN.md`
  - Expected: no matches in §12, or only lines that are explicitly historical.

- [ ] **Step 4: Commit**

```bash
git add PLAN.md
git commit -m "docs(plan): record the cron runner, browser downloads and notifications in PLAN.md"
```

### Task 3: README matches what shipped

**Files:**
- Modify: `README.md`:
  - **Features:** Search and harvesting, Export, Administration
  - **Mobile client:** the Run button
  - **Configuration:** the table
  - **Usage → CSV bulk pipeline**
  - **Testing:** the counts
  - **Deployment:** a pointer to the cron job
  - **Roadmap**

**Interfaces:**
- Consumes: the merged config and UI; read `config/cars-images.php` for every default you write.
- Produces: nothing.

- [ ] **Step 1: Make the edits**
  - **Features:**
    - Uploads of up to 50,000 queries (25 MB) run in the background, from a SiteGround cron job, with no browser needed.
    - Each import has a home page: status and place in line, a search meter with time left, a download meter, the activity log, Pause/Resume/Cancel/Retry failed.
    - The Imports list shows Status, Search % and Download.
    - Bell and email when an import finishes. Alerts when the runner stops or Wikimedia blocks it for long.
    - "Download all" builds ZIP parts in the user's browser, with resume and "only new"; nothing is stored on the server.
  - **Mobile client:** Run now puts the import in line and shows progress; it no longer drives the run.
  - **Configuration table:**
    - Add every Global Constraints setting, `CARS_DISPLAY_TIMEZONE` included ("Timezone for activity times and emails, e.g. `Asia/Manila`").
    - Update the three changed defaults.
    - Delete the `CARS_BULK_RUN_MAX_QUERIES` and `CARS_BULK_RUN_MAX_SECONDS` rows.
    - Keep `CARS_BULK_RUN_SLEEP_SECONDS`, described as "pause between queries in the background runner".
  - **Usage → CSV bulk pipeline:** upload → the import page shows Queued, then Running, then Finished (with a bell and email) → Download all → open the ZIP parts. Add one line: deleting the SiteGround cron job stops all background runs.
  - **Deployment:** one paragraph saying the background runner needs the SiteGround cron job, linking DEPLOYMENT.md §5.
  - **Roadmap:** the same removals and additions as PLAN.md "Still open" in Task 2, and drop the `app/Jobs/` mention.

- [ ] **Step 2: Verify**
  - Run: `grep -nE "CARS_BULK_RUN_MAX_(QUERIES|SECONDS)|queue worker|app/Jobs" README.md`
  - Expected: no output.
  - Run: `grep -c "CARS_RUNNER_MAX_SECONDS\|CARS_DISPLAY_TIMEZONE\|CSV_IMPORT_MAX_WAITING" README.md`
  - Expected: ≥ 3.

- [ ] **Step 3: Commit**

```bash
git add README.md
git commit -m "docs(readme): describe background runs, the import page, notifications and browser downloads"
```

### Task 4: DEPLOYMENT.md covers the cron job, PHP limits, mail and the new settings

**Files:**
- Modify: `DEPLOYMENT.md`:
  - **§4.5:** the `.env` example
  - **§5:** rewrite. "Setting up Laravel scheduler (optional)" becomes **"5. Background runner: the SiteGround cron job (required)"**
  - **New §5.1:** PHP upload limits
  - **New §5.2:** the email account
  - **§6.2:** the `config:cache` reminder

**Interfaces:**
- Consumes: the cron command **exactly as it runs on the server**. Copy it from Site Tools → Devs → Cron Jobs, because the PHP binary path matters (Review Focus 1). Also P4's mail setup, as documented in P4's PR.
- Produces: nothing.

- [ ] **Step 1: Make the edits**
  - **§5, required, not optional:**
    - Site Tools → **Devs → Cron Jobs** → **Create**: the interval and the command copied from the server, which runs `artisan schedule:run` with the PHP 8.3 binary and appends to a log file.
    - Choosing the interval: every minute keeps the default `CARS_RUNNER_MAX_SECONDS=50`. For a longer interval, set it to a little under the interval (spec §6.10).
    - **Stopping everything:** delete the cron job (the trash icon). It restarts where it left off when re-created.
    - How to tell it's working: the import page's "Background runner: last ran … ago", and the red banner when it stops.
  - **§5.1:** Site Tools → **Devs → PHP Manager → PHP Variables**: `upload_max_filesize` and `post_max_size` at 32M, and `max_execution_time` at least 120.
  - **§5.2:**
    - Site Tools → **Email → Accounts** → create the sending mailbox (for example `no-reply@artworkwebsite.com`).
    - Write the `MAIL_*` lines as P4 documented: names and placeholders only, never real values.
    - Set `CARS_ADMIN_ALERT_EMAIL`.
  - **§4.5 `.env` example:** add a commented block with the new `CARS_*` / `CSV_IMPORT_*` lines, `CARS_DISPLAY_TIMEZONE=Asia/Manila` as the example, and the `MAIL_*` placeholders.
  - **§6.2:** after any hand edit of `.env`, run `php artisan config:cache` with the deploy's PHP binary.

- [ ] **Step 2: Verify**
  - Run: `grep -nE "optional|does \*\*not\*\* require a queue worker or cron" DEPLOYMENT.md | grep -i cron`
  - Expected: no output. §5 no longer calls the cron optional.
  - Run: `grep -nE "MAIL_PASSWORD=[^<Y]" DEPLOYMENT.md`
  - Expected: no output (placeholders only).

- [ ] **Step 3: Commit**

```bash
git add DEPLOYMENT.md
git commit -m "docs(deploy): make the SiteGround cron job required and document PHP limits, mail and the new settings"
```

### Task 5: CHANGELOG, then open the PR

**Files:**
- Modify: `CHANGELOG.md` under `## [Unreleased]`

**Interfaces:**
- Consumes: the five phase PRs' descriptions (`gh pr list --state merged --limit 10`) and any entries those phases already added. Don't duplicate them.
- Produces: the PR.

- [ ] **Step 1: Write the entries** in the file's style: a bold lead sentence, then why. Group them under `### Added`, `### Changed`, `### Removed` and `### Fixed`.
  - **Added:**
    - the background runner and cron job (P1)
    - import statuses and the activity log (P1)
    - the waiting ceiling (P2)
    - the import home page, Imports list columns and runner banner (P3)
    - bell and email notifications with stall and long-block alerts (P4)
    - browser "Download all" with resume and "only new" (P5)
  - **Changed:**
    - upload caps 1,000 → 50,000 queries and 5 MB → 25 MB (P2)
    - Run actions and `run-chunk` queue instead of running (P1)
    - the mobile Run button (P1)
    - existing imports with waiting work were backfilled as paused (P1)
  - **Removed:**
    - the browser-driven `runNextChunk()` loop and its settings (P1)
    - the unused job classes (Task 1)
  - **Fixed:**
    - a Wikimedia block no longer leaves the interrupted query marked failed (P1)
    - a CSV with a UTF-8 byte-order mark is accepted (P2)

- [ ] **Step 2: Commit**

```bash
git add CHANGELOG.md
git commit -m "docs(changelog): record unattended runs, big uploads, the import page, notifications and browser downloads"
```

- [ ] **Step 3: Full suite, then push and open the PR**
  - Run: `… php artisan test` and `cd mobile && npx jest`
  - Expected: green.
  - Push `docs/p6-rollout` and open a PR against `main`. The body lists Tasks 1–5 and says Task 6's runbook is run on production separately.

### Task 6: Production rollout runbook (manual; Allan at the keyboard)

These are checks, not code. Each box names the observable result. Stop at the first box whose result doesn't appear, and fix that first. Write the measured values (A1 interval, B3 time, D3 speed) into the PR from Task 5, or into a comment on it.

**A. Pre-checks**

- [ ] **A1. The cron job is in place and the probe is gone.**
  - Site Tools → **Devs → Cron Jobs**.
  - Result: exactly one job running `schedule:run` from the app directory, with the PHP 8.3 binary. Its interval is noted (it should match P1's notes). **P1's temporary probe job (the one logging a timestamp every 10 s) is deleted.**
- [ ] **A2. The runner is alive.**
  - Admin panel → open any import's page.
  - Result: "Background runner: last ran N s ago", with N less than one cron interval plus a minute. No red "Background runner hasn't run since …" banner on any page.
- [ ] **A3. `.env` has every needed line, and the config is cached.**
  - Over SSH in the app directory, run:
    `grep -nE '^(CARS_|CSV_IMPORT_|MAIL_(MAILER|HOST|PORT|ENCRYPTION|SCHEME|USERNAME|FROM_ADDRESS|FROM_NAME))=' .env`
    This leaves out the password on purpose.
  - Lines that must be present:
    - `CARS_ADMIN_ALERT_EMAIL`
    - `CARS_DISPLAY_TIMEZONE` (Allan's answer, e.g. `Asia/Manila`)
    - the `MAIL_*` lines from P4
    - `CARS_RUNNER_MAX_SECONDS`, only if the cron interval is longer than one minute (spec §6.10)
    - no old `CSV_IMPORT_MAX_COMBOS=1000`, `…UPLOAD_KB=5120` or `…PROJECTED_IMAGES=5000`
  - After any edit, run `php artisan config:cache` with the deploy's PHP binary.
  - Then `php artisan config:show cars-images`.
  - Result: `display_timezone`, `admin_alert_email`, `csv_import_max_combos` (50000), `csv_import_max_upload_kb` (25600) and `runner_max_seconds` show the intended values.
- [ ] **A4. Mail actually sends.**
  - Use P4's test command if it added one. Otherwise:
    `php artisan tinker --execute='Illuminate\Support\Facades\Mail::raw("cars-search mail test", fn ($m) => $m->to("ALLAN_ADDRESS")->subject("cars-search mail test"));'`
  - Result: the message arrives within a few minutes. If it's in spam, mark it "not spam" and tell Rob to do the same for the finish emails.
- [ ] **A5. PHP upload limits.**
  - Site Tools → **Devs → PHP Manager → PHP Variables**.
  - Result: `upload_max_filesize` and `post_max_size` ≥ 32M, and `max_execution_time` ≥ 120.

**B. A small import, end to end**

- [ ] **B1. Upload `sample/100.csv`** (Admin → CSV Imports → Upload CSV).
  - Result: the toast reads "58 queries imported, 42 duplicates skipped, 0 invalid rows skipped". The import page shows **Queued** (or **Running**, 1st in line).
- [ ] **B2. It starts by itself.**
  - Result: within one cron interval the status becomes **Running**. The activity log shows "Uploaded by …" and "Search started", and **their times match your wall clock** (Review Focus 5). The search meter moves.
- [ ] **B3. It finishes.**
  - Result: the status is **Finished**, and the activity log ends with "Finished: … with images, … with no images, … failed". Note how long it took (seconds per query = elapsed / 58).
- [ ] **B4. Notifications.**
  - Result: the bell shows the finish notification for the uploader, and the email arrives. Check the inbox **and** spam (Review Focus 3). The activity log shows "Emailed …".
- [ ] **B5. Download all in Chrome.**
  - On the import page: **Download all**.
  - Result: the page shows the image count, the number of parts and the estimated size before starting. ZIP parts land in Downloads.
  - **If Chrome asks "This site is trying to download multiple files", click Allow** (Review Focus 4), then confirm part 2 arrives.
  - The download meter reaches **Done ✓**, the Imports list's Download column shows **Done ✓**, and the activity log shows "Download finished by …".
- [ ] **B6. Check the ZIPs.**
  - Open a part.
  - Result: it holds JPEGs no wider than 1600 px, named like the existing exports, plus `part-001.csv` with a saved/failed column. No file is left on the server: over SSH, `ls storage/app` shows no new ZIPs.
- [ ] **B7. "Download only new images".**
  - Result: it offers 0 images, or says there is nothing new.

**C. Stop switch and stall alert** (about 15 minutes; recommended once)

- [ ] **C1. Upload `sample/COMPLETE LIST = ALL VEHICLES - Test - Small.csv`** (3 queries), then **immediately** delete the cron job in Site Tools → Devs → Cron Jobs (trash icon).
  - Result: the import stays **Queued**.
- [ ] **C2. Wait `CARS_RUNNER_STALE_MINUTES` (10) plus a minute, then load any panel page.**
  - Result: the red banner "Background runner hasn't run since HH:MM. Check the SiteGround cron job." appears, and one runner-stopped email reaches `CARS_ADMIN_ALERT_EMAIL`.
- [ ] **C3. Re-create the cron job,** with exactly the same command and interval as A1.
  - Result: within one interval the banner disappears, and the import runs to **Finished**.

**D. The full list**

- [ ] **D1. Tell Rob a big run is starting,** and check his PC has room. The worst case is about 36 GB; the page shows the real estimate before a download.
- [ ] **D2. Upload `sample/COMPLETE LIST = ALL VEHICLES.xlsx - sorted.csv`.**
  - Result: the toast reads **"23,994 queries imported, 23,529 duplicates skipped, 0 invalid rows skipped"**, and the import is Queued, then Running.
- [ ] **D3. After about 2 hours, write down** the done count, the elapsed time and the "time left" estimate. Seconds per query = elapsed seconds / done.
  - Result: a measured speed. The upload page's estimate assumes 2–5 s per query, so if the measurement falls outside that range, do Task 7.
- [ ] **D4. While it runs (check a few times a day):**
  - "Paused: Wikimedia asked us to slow down" entries in the activity log. They're expected now and then. A long block sends an alert after `CARS_BLOCK_ALERT_HOURS`.
  - Admin → **Error Events**: a sudden rise in `search_run` failures means something is wrong; read a few.
  - The red runner banner must not appear.
  - SiteGround resource usage: Site Tools → **Statistics**, or any SiteGround email about usage.
  - **To stop everything:** Pause the import on its page, or delete the cron job. Both resume cleanly.
- [ ] **D5. On finish:**
  - Result: the bell and the email reach the uploader. Rob runs **Download all** in Chrome (Allow multiple downloads) and can stop and **Resume download** any time.

### Task 7: Recalibrate the upload page's estimate (only if D3 is outside 2–5 s per query)

**Files:**
- Modify: `app/Filament/Resources/CsvImportResource/Pages/CreateCsvImport.php`, the constants `ESTIMATED_SECONDS_PER_QUERY_LOW` and `…_HIGH` (added by P2)
- Test: `tests/Feature/Filament/CsvUploadLimitsTest.php`, the exact copy in `test_the_cost_note_describes_background_runs`

**Interfaces:**
- Consumes: `CreateCsvImport::apiDownloadCostNote(): string`, as P2 shipped it.
- Produces: nothing.

- [ ] **Step 1: Update the test's expected string first.** Set the low and high to the measured speed rounded down and up to whole seconds. Recompute minutes per 1,000 queries as `round(1000*s/60)` and full-CSV hours as `round(50000*s/3600)`.
- [ ] **Step 2: Run** `… php artisan test --filter=CsvUploadLimitsTest`
  - Expected: FAIL (the old numbers).
- [ ] **Step 3: Change the two constants and their comment** ("measured on production on YYYY-MM-DD: N s/query").
- [ ] **Step 4: Run it again.**
  - Expected: PASS. Then run the full suite: green.
- [ ] **Step 5: Commit and open a small PR**

```bash
git add app/Filament/Resources/CsvImportResource/Pages/CreateCsvImport.php tests/Feature/Filament/CsvUploadLimitsTest.php
git commit -m "fix(imports): recalibrate the upload page's run-time estimate to the measured production speed"
```

---

## Self-review notes

- **Spec coverage:**
  - §6.9 steps 2–4 are consolidated in A3–A5. Step 1 (the cron job) is P1's and is verified in A1–A2.
  - §7's P6 row: Tasks 1–6.
  - §14's PLAN.md amendments: Task 2.
  - §6.10 (longer cron interval): A3's `CARS_RUNNER_MAX_SECONDS` line and DEPLOYMENT.md §5.
- **Coordinator addition:** `CARS_DISPLAY_TIMEZONE` / `App\Support\DisplayTime` (P3) appears in Global Constraints, Task 3, Task 4, A3 and B2. P5's `App\Services\Downloads\DownloadStatusLabel` needs nothing from P6.
- **Not repeated from the code:** every default is read back from the merged `config/cars-images.php` in Task 3, so the plan can't drift from what shipped.
