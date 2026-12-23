# Unattended Runs, Big Uploads and Browser Downloads — Design

**Date:** 2026-12-23
**Status:** Draft, reviewed; awaiting Allan's approval
**Project:** cars-images-api (Laravel 13 + Filament 5, SiteGround shared hosting)
**Replaces on the roadmap:** PLAN.md §12 "Run bulk search and bulk download on a queue worker" and "Save downloads and exports to the `cars` disk"

Decisions Allan made in the design conversation are stated plainly. Choices
Claude made on his behalf are marked **(my call)**: they can be overturned
without reopening the rest.

---

## 1. Why

Rob uploads the vehicle lists. He may upload the full list at any time,
possibly more than once, and Allan has no way to limit what he uploads. The
full list (`sample/COMPLETE LIST = ALL VEHICLES.xlsx - sorted.csv`) has
**47,523 rows**. These collapse to **23,994 unique year + make + model
queries** (5,136 make/model pairs, 144 makes, years 1984–2025), which is at
most **119,970 images** at 5 per query.

Today the system cannot take that file:

- The upload is refused by three limits: 5 MB file size (the file is
  15.7 MB), 1,000 unique queries and 5,000 projected images.
- Even with the limits raised, a run only advances while someone keeps the
  Search Queries page open, because the browser drives it (Livewire
  polling calls `runNextChunk()`). At roughly 2–5 seconds per query, the
  full list needs 13–33 hours of an open tab. This is an estimate, not a
  measurement.
- Getting the images out means ZIPs of at most 100 images, each built on the
  server: about 1,200 separate downloads. The server downloads each
  full-size original from Wikimedia and resizes it with GD, which is slow
  and CPU-heavy on shared hosting.

What Allan wants:

1. The system **accepts the big upload** and **works through it on its own**,
   on SiteGround, with nobody watching.
2. People are **told when a run is complete**, by email or the notification
   bell.
3. Rob **downloads every image found to his own PC**. **No ZIP is stored on
   the hosting.**
4. **Nothing is confusing.** There are logs of completed searches and
   completed downloads, and a meter showing progress.

## 2. Goals, non-goals, anti-goals

**Goals**
- Uploads of up to 50,000 unique queries and 25 MB are accepted.
- Queries run unattended in the background on SiteGround, one import at a
  time, oldest first, keeping today's Wikimedia politeness.
- Each import has one home page: status, a search meter, a download meter,
  an activity log, and the buttons.
- A finished import notifies the uploader by bell and email.
- "Download all" saves every image of an import to Rob's PC as numbered ZIP
  parts that Rob's browser builds. "Download only new images" and resuming
  after an interruption work.
- A stopped background runner is noticed: a banner in the panel plus an
  email.

**Non-goals**
- Moving the mobile web app from Netlify to SiteGround. That is a separate
  small plan.
- Mobile app screens for downloads. The one mobile change in this project is
  the small fix in §6.2 ("The phone app"), so the app does not stall once
  the server runs the queries.
- Storing images or ZIPs on the server.
- Roles and permissions. Every signed-in user can use the panel, as today.
- Reordering the queue, or running two imports at once.
- Avoiding duplicates across imports when downloading. "Only new" means new
  within this import.

**Anti-goals** (a failure even if everything technically works)
- A run that silently stops, with nothing on screen saying so.
- A SiteGround account throttled for CPU, or the server's IP blocked by
  Wikimedia because the runner was impolite.
- ZIPs or images piling up on the hosting disk.
- Rob unsure what he already has, or downloading duplicates without
  knowing.
- Breaking the mobile app. Its `SearchStatusSchema` is a strict
  `z.enum(['pending','running','completed','failed'])`.

## 3. What exists today (what this builds on)

- **Import:** `CsvQueryImporter` streams the CSV, de-duplicates on
  `year|make|model`, checks three caps from `config/cars-images.php`, and
  inserts one `car_searches` row per unique query (`status = pending`,
  `csv_import_id` set) in chunks of 500 inside one transaction.
  `CreateCsvImport` is the upload page.
- **Running one query:** `RunSearchQueryAction::execute()` calls
  `CarImageSearchService::runSearch()`, marks the query `failed` on error, and
  on a Wikimedia block writes `wikimedia_block_events` and `error_events`,
  then rethrows `WikimediaBlockedException`, which carries `statusCode` and
  `retryAfterSeconds`.
- **Running a chunk:** `RunChunkAction` runs up to 50 `pending`/`failed`
  queries of one import, within 10 seconds and with a 1-second pause between
  them, and stops at a block. It is used by
  `POST /api/v1/searches/run-chunk` (the mobile app).
  `ListSearchQueries::runNextChunk()` has its own copy of the loop and is
  driven by `wire:poll.keep-alive.1s` in `bulk-run-progress.blade.php`.
- **Results and exports:** the `Results` page shows the coverage panel
  (`ImportCoverage`, all SQL counts), a 100-image ZIP built on the server
  (`BatchZipBuilder` with `ImageResizer`: 1600 px, JPEG quality 82,
  transparency flattened onto white), and a CSV export (`BatchCsvExporter`).
  Filenames come from `FilenameBuilder`.
- **`car_images`** already stores `width`, `height`, `source_url`,
  `thumbnail_url`, `download_status` and `download_path`.
- **Import view page:** `ViewCsvImport` is nearly empty: file, rows, counts,
  who, when, and a "Go to queries" button.
- **Notifications:** only toast notifications (`Notification::make()`). The
  panel has no database notifications (no bell) and no `notifications`
  table. Mail is unconfigured (`MAIL_MAILER=log` in `.env.example`).
- **Scheduler:** nothing is scheduled (`routes/console.php` has only the
  example command).

## 4. Constraints

- **Hosting:** SiteGround shared hosting, PHP 8.3, no Node, no queue worker.
  `QUEUE_CONNECTION=sync`, `CACHE_STORE=file`, MySQL. Cron jobs are
  available in Site Tools → Devs → Cron Jobs.
- **The shortest cron interval SiteGround allows is unconfirmed.** A forum
  thread mentions SiteGround recommending 30 minutes, so every-minute may
  not be allowed. Whether SiteGround kills long CLI processes is also
  unknown. The runner's time budget must therefore be a setting, and
  nothing may depend on a process finishing cleanly.
- **Deploy:** GitHub Actions over SSH runs `git reset --hard origin/main`,
  `composer install --no-dev`, `migrate --force`, `filament:upgrade`,
  `config:cache`, `route:cache` and `view:cache`. Nothing runs npm, so any
  JavaScript must be a committed file that needs no build step on the
  server. Assets registered with Filament's asset system are published by
  `filament:upgrade`. After editing `.env` by hand on the server, run
  `php artisan config:cache`.
- **Panel styling:** the panel loads only Filament's precompiled CSS, with
  no app Tailwind build. New UI uses Filament components and inline styles,
  as `bulk-run-progress.blade.php` does.
- **Wikimedia (verified 2026-12-23 from a home connection):**
  `upload.wikimedia.org` answers with `access-control-allow-origin: *`.
  Resized images are served only at standard widths
  (…960, 1280, 1920, 3840): 1920 → 200, 1280 → 200, **1600 → 400**. Server
  IPs such as SiteGround's are refused resized images altogether, which is
  why the server-side ZIP downloads originals.
- **Mobile contract:** `ContractFixturesTest` generates the fixtures that the
  app's Zod schemas are tested against. No new value may appear in a search's
  `status`.

## 5. Approaches considered

**Running the queries**

| | Approach | Outcome |
|---|---|---|
| **A** | Accept the big upload; a cron-driven runner works through waiting query rows in the database | **Chosen by Allan.** The database rows are already the queue, each with its own status. |
| B | Split the file into ~24 imports of ≤1,000 queries, then run them by cron | Same cron work, plus splitting code, plus 24 imports to page through. The runner already works in small bites, so splitting adds nothing. |
| C | Only raise the limits | No code, but someone must keep a tab open for about a day. Rob won't. |

A Laravel queue (database driver, `queue:work --stop-when-empty` from cron)
was also considered. It would add ~24,000 job rows that repeat what
`car_searches.status` already records, with retry semantics that fight the
block-pause behaviour. Not chosen **(my call)**.

**What triggers the runner**

| | Approach | Outcome |
|---|---|---|
| **1** | A SiteGround cron job, created once in Site Tools → Devs → Cron Jobs | **Chosen by Allan**, because he can add and remove it himself. Removing it is the off switch for all background runs. |
| 2 | The deploy installs the cron entry over SSH (`crontab`) | No manual step, but unverified whether SiteGround allows `crontab` over SSH. |
| 3 | A GitHub Actions schedule connects over SSH and runs the runner | At best every 5 minutes; delayed or dropped under load; switched off after 60 days without repo activity; production jobs on Actions are a grey area in GitHub's terms. |
| 4 | An outside scheduler website calls a secret runner URL | Every minute, but a third-party dependency and a secret URL to protect. |

**Getting the images to Rob's PC**

| | Approach | Outcome |
|---|---|---|
| D1 | The server builds ZIP parts; Rob's browser saves them one by one | Reuses today's ZIP code, but SiteGround downloads every full-size original and resizes it: days of work and heavy CPU on shared hosting. |
| **D2** | Rob's browser fetches each image straight from Wikimedia (1920 px), shrinks it to 1600 px, packs ZIP parts and saves them to his PC | **Chosen by Allan.** The server only hands out the list and records progress, and stores nothing. |

Two more were dropped. Storing resized images on the server breaks the
no-storage rule. A plain list of links needs a download tool on Rob's side
and loses the filenames.

**Avoiding confusion**

| | Approach | Outcome |
|---|---|---|
| **One home page per import** | Status, two meters, an activity log and the buttons on the import's View page, plus status columns on the Imports list | **Chosen by Allan.** |
| Separate log pages | "Search log" and "Download log" menu items | More places to look, which is the confusion we're removing. |
| Notifications only | Email or bell at the end | Says when a run ended, not whether it is moving. |

## 6. Design

### 6.1 Import lifecycle

An import gets a status:

```
queued ──► running ──► finished
   │          │  ▲         │
   │          ▼  │         │  (Retry failed puts it back in line)
   └──────► paused         ▼
   └──────────────────► cancelled
```

- **queued:** has waiting queries and is in line. The page shows its place
  ("2nd in line").
- **running:** the import at the front of the line, which the runner is
  working on.
- **paused:** someone pressed Pause. The runner skips it. On Resume it
  rejoins the line in its original place, because the line is ordered by
  import id **(my call)**.
- **cancelled:** the runner never takes its remaining queries. Completed
  results stay visible and downloadable. Its remaining queries **keep the
  status `pending`**, so no new search status reaches the mobile app; the
  page shows them as "not run (cancelled)" **(my call)**.
- **finished:** no `pending` queries remain. Queries that ended `failed`
  count as finished work; the runner **never retries them on its own**
  **(my call)**, so a query that always fails cannot keep an import
  unfinished or hit Wikimedia every minute. **Retry failed** sets them back
  to `pending` and the import back to `queued`. When it finishes again, it
  notifies again. Cancelled is final: a cancelled import offers no Retry
  failed **(my call)**.

**Existing imports when P1's migration runs** **(my call)**:
- An import with queries still waiting (`pending`, `failed` or stuck
  `running`) becomes **paused**. Nothing hits Wikimedia by surprise when the
  cron is switched on, and Allan resumes the ones he wants.
- An import with nothing waiting becomes **finished**, with no notifications
  sent.
- Queries stuck at `running` from dead browser requests go back to
  `pending`.

New imports start **queued**. Nobody has to click Run (Allan's decision via
approach A).

A Wikimedia block is a state of the **runner**, not a status of the import.
The running import stays `running`, and the page says it is paused by
Wikimedia until a given time.

### 6.2 Background runner

- **Entry point:** an Artisan command, scheduled every minute with Laravel's
  scheduler. The SiteGround cron job calls `artisan schedule:run` at the
  shortest interval SiteGround allows.
- **Each invocation:**
  1. Takes the **runner lock** without waiting. If another runner holds it,
     it exits. The lock **expires on its own** (time budget plus a margin,
     on the order of 5 minutes), so a killed process cannot block the runner
     for long. The scheduler's default overlap lock lasts 24 hours and is
     not acceptable here.
  2. Writes a **heartbeat** ("runner ran at …"), stored in the database so
     that clearing the cache does not fake a stall **(my call)**.
  3. **Recovers stale claims:** queries left `running` for longer than a few
     minutes (a killed runner) go back to `pending`.
  4. If a **Wikimedia block** is in force ("blocked until" is in the future),
     it exits.
  5. Takes the front import (lowest id among `queued`/`running`; it skips
     `paused` and `cancelled`) and marks it `running`. The first time, it
     records the "Search started" activity event.
  6. **Claims** one query at a time with a single conditional update
     (`pending` → `running`; `failed` is never claimed, see §6.1), so even
     if the lock ever failed, two runners could not run the same query. It runs the query through
     `RunSearchQueryAction` (or reuses an earlier result, see below), waits
     the configured pause (1 second today), and repeats until the **time
     budget** (`CARS_RUNNER_MAX_SECONDS`, default 50) is used or there is no
     work. When the front import runs out of work, it moves to the next
     import within the same budget.
  7. **On a block:** puts the interrupted query back to **`pending`**. Today
     `RunSearchQueryAction` marks it `failed`, which would leave one wrongly
     failed query per block. It then stores "blocked until" = now +
     `retryAfterSeconds`, or a configured default (proposal: 15 minutes) when
     Wikimedia gives none.
     It records a "Paused: Wikimedia asked us to slow down" activity event and
     exits. When the block lifts, the next run records "Search resumed".
  8. **On finishing an import:** sets `finished`, stamps the time, records
     the activity event, and fires a Laravel event (`ImportFinished` or
     similar) that the notification code listens to.
- **Only the cron runner runs CSV queries.** Every other path now *queues*
  work instead of running it:
  - **The panel's Run / Run selected / Run all pending** on Search Queries
    put queries back to `pending` (and a paused import back in line) and let
    the runner do the work. The browser-driven `runNextChunk()` loop is
    removed.
  - **The phone app** **(my call, after review)**. Today its "Run N
    queries" button drives the run by calling
    `POST /api/v1/searches/run-chunk` in a loop (`useBulkRun.ts`). That loop
    only fires again when `remaining` changes, so a server that stopped
    running chunks would leave it stuck at "running". It could also run a
    paused or cancelled import, undoing a Cancel. So:
    - `run-chunk` keeps its route and response shape, but **runs nothing**.
      It puts the import in line (resuming it if paused; refusing if
      cancelled) and returns the current counts. An additive `import_status`
      field tells the app the import's state.
    - The app's hook stops looping on `run-chunk`. While the import is
      queued or running, it **polls a read endpoint** for progress (reads
      allow 120/min; `run-chunk` is throttled to 10/min), and it stops when
      the import is finished, paused or cancelled. The button reads "Run in
      the background" and is hidden for cancelled imports.
    - This ships **in P1**, because once P1 deploys the old loop would
      stall. Merging it publishes the mobile web build, as any mobile change
      on `main` does.

  The **runner lock** still guards against two cron invocations
  overlapping, and the claim (step 6) guards against everything else.

  Ad-hoc searches (the Car Image Search form, Refresh from Wikimedia) keep
  running inline as today **(my call)**.
- **Reusing earlier results.** Before calling Wikimedia for a query, the
  runner looks for a completed query with the same make, model, year and
  images-per-year from an earlier import, completed within
  `CARS_REUSE_DAYS` (proposal: 30). If it finds one, it copies that query's
  image rows to this query and marks it completed, without contacting
  Wikimedia. Transmission and colour are ignored because they no longer
  affect retrieval. Copied rows keep their machine flags (`make_confirmed`,
  `year_confirmed`) and review verdict **(my call)**. This is what makes a
  second upload of the same list take minutes, not a day.
- **Pacing stays polite:** a 1-second pause between queries, Wikimedia's
  `maxlag`, retries with backoff, and response caching. Runs are serial;
  there is never any parallelism toward Wikimedia.
- **Throughput and the time estimate:** the time left is estimated from the
  rate over the last ~30 minutes of completed queries, and is shown as a
  rounded estimate ("about 9 h left").

### 6.3 Big uploads

- **New caps:**
  - 50,000 unique queries (was 1,000)
  - 250,000 projected images (was 5,000)
  - 25 MB file size (was 5 MB)

  Livewire's own temporary-upload limit (12 MB by default) is raised to
  match. On the server, PHP's `upload_max_filesize` and `post_max_size` must
  be at least 32 MB (a manual step).
- **Waiting ceiling:** if the queries already waiting across all imports plus
  the new file's queries would exceed **100,000**, the upload is refused with
  a message stating how many are waiting **(my call)**.
- The importer keeps reading the file line by line. Builder to confirm that
  parsing 47,523 rows and inserting 23,994 rows finishes comfortably within
  a web request.
- No special blocking of duplicate files: reuse (§6.2) makes a repeat upload
  cheap **(my call)**.

### 6.4 The import's home page, and the Imports list

The import's View page becomes the one place to look. It refreshes itself by
polling every few seconds.

```
Imports › COMPLETE LIST = ALL VEHICLES.csv                 [Pause] [Cancel]
Uploaded by Rob · Dec 23 13:02 · 47,523 rows → 23,994 queries

● RUNNING (1st in line)              Background runner: last ran 40 s ago ✓

SEARCH    ██████████░░░░░░░░░░  11,240 / 23,994 (47%) · about 9 h left
          8,410 with images · 2,610 no images · 220 failed  [Retry failed]

DOWNLOAD  available when the search finishes

ACTIVITY
  13:02  Uploaded by Rob, 23,994 queries waiting
  13:03  Search started
  02:14  Paused: Wikimedia asked us to slow down (retrying 02:29)
  02:30  Search resumed
```

After the run:

```
● FINISHED Dec 24 08:40 · took 19 h 38 min · ✉ emailed Rob

SEARCH    ████████████████████  23,994 / 23,994 ✓
          17,900 with images (61,200 images) · 5,800 none · 294 failed
DOWNLOAD  ███████░░░░░░░░░░░░░  part 87 of 306 · 17,400 / 61,200 images
          by Rob · last part saved 09:58 · 12 images failed
          [Resume download]  [Download only new images]
```

- **Search meter:** done / total and the percentage. "With images", "no
  images" and "failed" are each a link to the Search Queries list filtered to
  this import and that outcome. This list is the **search log**. While
  blocked, the meter says "Paused: Wikimedia asked us to slow down,
  retrying at HH:MM".
- **Download meter:** §6.6.
- **Activity log:** milestones in time order: uploaded, search started,
  paused (block or person), resumed, cancelled, finished, failed queries
  retried, download started/resumed/finished, notification sent. It is
  stored in its own table, **not** in `error_events`, which is pruned after
  30 days and capped at 500 per import. Milestones live as long as the
  import does.
- **Buttons:**
  - Pause / Resume
  - Cancel (asks for confirmation)
  - Retry failed
  - Download all / Resume download / Download only new images (§6.6)
- **Imports list:** new columns for **Status** (with its place in line),
  **Search %** and **Download** (–, "part 87/306", "Done ✓").
- **Runner banner:** on every panel page, when queries are waiting and the
  heartbeat is older than `CARS_RUNNER_STALE_MINUTES` (proposal: 10). Text:
  "Background runner hasn't run since 14:05. Check the SiteGround cron
  job."
- **Search Queries page:** the existing progress callout becomes
  display-only. It shows the same numbers and no longer drives anything.

### 6.5 Notifications

Allan asked for email or bell. Both are used **(my call)**: the bell is
reliable inside the panel, and email reaches Rob when he isn't looking at it.

- **Bell:** Filament database notifications are switched on for the panel.
  This needs the `notifications` table.
- **Import finished:** the uploader gets a bell notification **and** an email
  with the totals (queries run, with images, no images, failed, image count)
  and a link to the import page. Other users get the bell **(my call)**.
- **Blocked too long:** if the runner has been held off by Wikimedia for more
  than `CARS_BLOCK_ALERT_HOURS` (proposal: 3), the uploader of the running
  import and `CARS_ADMIN_ALERT_EMAIL` are told once per block episode.
- **Runner stopped:** besides the banner (§6.4), an email goes to
  `CARS_ADMIN_ALERT_EMAIL`, at most once per stall. A dead cron job cannot
  send anything, so the check runs whenever someone loads a panel page.
  Limitation: if nobody opens the panel, no email is sent. An external
  uptime monitor on a "runner health" URL would close this gap but is out
  of scope.
- **Sending mail:** SMTP through a SiteGround mailbox (for example
  `no-reply@artworkwebsite.com`), set with `MAIL_*` in the server's `.env`.
  Mail is sent synchronously. A mail failure is logged to the error log
  and must never stop the runner.

### 6.6 Download all, in Rob's browser

- **When:** available once the import is finished or cancelled. While it is
  running, the button reads "available when the search finishes"
  **(my call)**.
- **Which images:** every image the import found, **except those a reviewer
  marked `rejected`**. "Rejected" means a person said "this image is
  wrong". Pending and approved images are included. The page says how many
  rejected images were left out **(my call)**. "Only new" uses the same
  filter.
- **Before starting:** the page shows the image count, the number of parts
  and an estimated total size (~300 KB per image), so Rob knows to expect,
  for example, "about 18 GB in 306 files" **(my call)**.
- **A download run** records who started it, when, the mode (all / only new),
  the image count, the part size and the part count. **The run's image list
  and part boundaries are fixed when it starts**, so a resume or a part
  report can never shift what "part 12" contains.
- **For each part,** the browser asks the server for the part's list through
  the page's own Livewire component (no new public API, signed-in users
  only). Each entry has:
  - the **final filename**, built on the server with the existing filename
    rules, so it matches today's ZIP and CSV export
  - **the Wikimedia URL to fetch:** the 1920 px standard thumbnail when the
    image is wider than 1920 px (`width` is stored), otherwise the original
  - the metadata for the part's CSV
- **In the browser:**
  - It fetches **3 images at a time** (a setting), sending no custom headers,
    because those would force a cross-origin preflight.
  - It retries 429 and 5xx responses with backoff, honouring `Retry-After`.
  - It shrinks each image to at most **1600 px wide**, as JPEG quality 82
    with transparency flattened onto white. This matches `ImageResizer`, so
    the files look like today's ZIP.
  - It adds the images to the part's ZIP, plus `part-NNN.csv`: today's export
    columns plus a saved/failed column with the reason.
  - It saves `<import-name>-part-NNN-of-MMM.zip` to Rob's Downloads folder.
  - It then **reports the part** to the server: images saved, and images
    failed with reasons.
- **The server** records the part in the **download log** (part number,
  images saved, images failed, who, when) and stamps each saved image as
  downloaded (when and by whom). Today's single-image download keeps its
  meaning.
- **Part size:** 200 images (a setting), about 60 MB per ZIP, so the
  browser's memory stays bounded.
- **Resume:** if the tab closes, **Resume download** continues from the first
  part that was not reported. The interrupted part is fetched again. Chrome
  may save it as `…(1).zip`, and the page tells Rob he can delete the
  incomplete copy.
- **Download only new images:** a new run over this import's images that have
  never been stamped as downloaded. This includes images that failed before.
- **Download meter:**
  - In Rob's tab: part X of M, images done of total, failures, speed, the
    time left, and Pause / Stop.
  - For anyone else viewing the page: the last progress the server recorded
    (who, how many parts, when the last part was saved).
- **Honest limit:** "part saved" means Rob's browser built the ZIP and handed
  it to the browser to save. If he deletes the files later, the server
  cannot know.
- **JavaScript:** one committed script (plus a small vendored ZIP library
  with a permissive licence), registered with Filament's asset system. There
  is no build step on the server. It requires a current Chrome or Edge; it
  uses only `fetch`, image decoding, a canvas and Blob downloads, so Firefox
  should also work. Safari is not required.
- **Unchanged:** the Results page's 100-image ZIP and CSV export stay as they
  are.

### 6.7 What must be stored (not a schema)

- Import status, place in line, started/finished/paused/cancelled times.
- Import activity events (import, type, message, details, person, time).
- Runner state: heartbeat, "blocked until", alerts already sent (so each
  alert goes out once).
- Download runs (import, person, mode, counts, part size, fixed image
  list/boundaries, started/finished) and download parts (run, part number,
  saved/failed counts, time).
- On each image: downloaded at / by.
- Laravel's `notifications` table.

### 6.8 New settings

| Setting | Default | Purpose |
|---|---|---|
| `CARS_RUNNER_MAX_SECONDS` | 50 | Time budget per runner invocation. Raise it if SiteGround's cron interval is longer than a minute. |
| `CARS_RUNNER_STALE_MINUTES` | 10 | Heartbeat age that triggers the banner and the email |
| `CARS_REUSE_DAYS` | 30 | How old an earlier result may be and still be reused |
| `CARS_BLOCK_DEFAULT_MINUTES` | 15 | Pause after a block when Wikimedia gives no `Retry-After` |
| `CARS_BLOCK_ALERT_HOURS` | 3 | Block length that triggers a notification |
| `CARS_ADMIN_ALERT_EMAIL` | (none) | Receives runner-stopped and long-block emails |
| `CARS_DOWNLOAD_PART_SIZE` | 200 | Images per ZIP part |
| `CARS_DOWNLOAD_CONCURRENCY` | 3 | Simultaneous image fetches in Rob's browser |
| `CSV_IMPORT_MAX_COMBOS` | 50000 | Raised from 1000 |
| `CSV_IMPORT_MAX_PROJECTED_IMAGES` | 250000 | Raised from 5000 |
| `CSV_IMPORT_MAX_UPLOAD_KB` | 25600 | Raised from 5120 |
| `CSV_IMPORT_MAX_WAITING` | 100000 | Ceiling on queries waiting across all imports |

The dead `CARS_BULK_RUN_MAX_SECONDS` / `bulk_run_max_seconds_per_chunk`
setting is either removed or reused for `CARS_RUNNER_MAX_SECONDS`; the
builder chooses. The browser-driven auto-chunk settings go once
`runNextChunk()` is removed, unless the API still needs them.

### 6.9 Manual steps on SiteGround

Allan logs in and clicks through these. No Chrome tool is connected in
Claude's sessions, so each plan gives exact click paths. No code files are
created by hand, because code arrives through the deploy.

1. **Cron job, set up *before* P1 is merged** (Site Tools → Devs → Cron
   Jobs): run the site's PHP 8.3 binary with `artisan schedule:run` at the
   shortest interval offered, from the app directory (paths from
   `DEPLOYMENT.md`). Until P1 deploys, `schedule:run` finds nothing
   scheduled and does nothing. The moment P1 deploys, the runner starts.
   Otherwise production could not run CSV queries at all between P1's
   deploy and the cron's creation, because P1 removes the browser-driven
   run. Record the interval chosen. This is Allan's chosen trigger (§5).
   **Deleting this cron job stops all background runs**, and the runner
   banner then shows within `CARS_RUNNER_STALE_MINUTES` whenever queries
   are waiting. Re-creating it resumes from where the runs stopped.
1a. **Process-time probe, also before P1 is merged:** a temporary cron entry
   runs a one-line command that logs a timestamp every 10 seconds for up to
   30 minutes (the P1 plan gives it ready to paste). The log shows how long
   SiteGround lets a CLI process live. `CARS_RUNNER_MAX_SECONDS`, the lock
   expiry and `CARS_RUNNER_STALE_MINUTES` are then set from the measured
   interval and lifetime. The defaults in §6.8 assume an every-minute cron.
   Remove the probe entry afterwards.
2. **PHP settings** (Site Tools → Devs → PHP Manager → PHP Variables):
   `upload_max_filesize` and `post_max_size` ≥ 32M.
3. **Email account** for sending (Site Tools → Email → Accounts), then add the
   `MAIL_*` lines to `.env`.
4. **New `CARS_*` / `CSV_IMPORT_*` lines** in `.env`, then
   `php artisan config:cache`.

### 6.10 If SiteGround's cron is too slow

This depends on the interval SiteGround offers (open question, §13) and the
probe (§6.9 step 1a).

- **Every minute (or a few minutes) is allowed:** nothing more is needed.
- **Only every 15–30 minutes, but long processes survive:** raise
  `CARS_RUNNER_MAX_SECONDS` to just under the interval (for example 25
  minutes for a 30-minute cron). Nothing else changes.
- **Long interval and short process lifetime:** add a second trigger that
  runs one runner slice under the same lock. Two candidates:
  - **An open import page nudges the runner:** while someone has the page
    open, it calls the runner about once a minute. That is today's habit,
    turned into an optional accelerator.
  - **An external free scheduler** calls a secret runner URL every minute.
    This adds a third-party dependency.

  Choose once the facts are known.

## 7. Phases

Each phase gets its own plan and can run in its own chat on its own branch.

| Phase | What it delivers | Needs |
|---|---|---|
| **P1 Runner** | Import statuses and the backfill of existing imports, the activity-event table and the code that writes events, the runner command, schedule, lock, claims, stale recovery, block pause (the interrupted query goes back to `pending`), heartbeat, reuse of earlier results, the `ImportFinished` event, and Pause/Resume/Cancel/Retry as domain actions (no buttons). `runNextChunk()` is removed and the Search Queries progress callout becomes display-only; Search Queries actions and the API's `run-chunk` become queue actions; the phone app's hook polls instead of looping. **SiteGround cron and the probe are set up before merge** (§6.9 steps 1 and 1a). | — |
| **P2 Big uploads** | New caps, the Livewire upload limit, the waiting ceiling, and the new import starting `queued`. | P1 |
| **P3 Import page** | The home page with the search meter, activity log and buttons; Imports list columns; the runner banner. | P1 |
| **P4 Notifications** | Bell, finished email, long-block alert, runner-stopped email, mail settings. | P1 |
| **P5 Browser download** | Download runs and parts, the downloaded stamp, part lists, the browser downloader and ZIP library, the download meter, Resume, and "Only new". | P3 |
| **P6 Rollout and docs** | The remaining SiteGround steps (§6.9 steps 2–4; the cron is already running since P1); a small import, then the full list on production; PLAN.md, README, DEPLOYMENT.md and CHANGELOG updated. | P2–P5 |

P2's upload limits and P4's mail settings each need their own server step
(§6.9 steps 2 and 3) when they merge. Each plan lists the server steps it
needs.

**Order:** P1, then P2, P3 and P4 in parallel, then P5, then P6. P3 and P4
both touch the panel provider (banner hook vs. database notifications); the
second to merge resolves a small conflict.

## 8. Testing

- **Runner (PHPUnit):**
  - lock taken, busy and expired
  - claims cannot double-run a query
  - stale claims recovered
  - block pause, with and without `Retry-After`
  - reuse found and not found (window, images-per-year)
  - import order; skipping paused and cancelled imports
  - finish detection fires the event once per finish; Retry failed re-queues
  - `run-chunk` queues and runs nothing, refuses cancelled imports, and keeps
    the contract (`ContractFixturesTest` stays green, the additive
    `import_status` included)
  - a block puts the interrupted query back to `pending`, not `failed`
  - the migration backfill (paused / finished / stuck `running` reset), with
    no notifications sent
- **Phone app (Jest):** the bulk-run hook polls while queued or running,
  stops when finished, paused or cancelled, and hides Run for cancelled
  imports.
- **Uploads:** caps, the waiting ceiling, a full-size fixture (a generated
  ~24,000-query CSV) imported within a reasonable time.
- **Page:** each status renders; the meter numbers equal `ImportCoverage`;
  the links filter correctly; the banner appears and disappears with the
  heartbeat age.
- **Notifications:** `Notification::fake()` and `Mail::fake()` for finish,
  long block and stall, each sent exactly once per episode; a mail failure
  doesn't stop the runner.
- **Downloads (server side):** part lists stay fixed across resume; part
  reports stamp images; "Only new" excludes stamped images; permissions.
- **Downloads (browser):** there is no JavaScript test setup for the panel.
  Keep the script small, and check it with a headless browser script against
  a small import (the Playwright MCP is unreliable on this machine). The
  builder decides how far to automate this.

## 9. Risks

| Risk | Mitigation |
|---|---|
| SiteGround allows only 15–30-minute cron, or kills long CLI processes | Measured before P1 merges (§6.9 step 1a). The time budget is a setting; the lock expires; stale claims recover; the heartbeat banner exposes a dead cron. If the measurement shows a long interval *and* short process lifetimes, the runner would run only a small share of the time, and a second trigger would be needed (see §6.10) |
| Wikimedia blocks the server IP during a day-long run | Automatic pause and resume; the long-block alert |
| Wikimedia throttles Rob's IP over tens of thousands of images | 3 at a time, backoff on 429, resumable parts |
| Rob's disk space (worst case ~120,000 × ~300 KB ≈ 36 GB) | Size estimate shown before starting; the real count is usually well below the maximum |
| SiteGround email lands in spam | The bell is the primary channel; email is an extra |
| The mobile app breaks on a new value | No new search status; the API stays additive and compatible |
| A duplicate `(1).zip` after a resume | The page explains it; parts are whole and replaceable |

## 10. Left to the builder

- Table and column names; whether import status is a column or derived;
  where the heartbeat and "blocked until" live (DB-backed).
- The command's name; the lock's exact expiry margin; the stale-claim age.
- How the fixed image list for a download run is stored (snapshot ids vs. a
  deterministic query frozen by id range).
- The ZIP library (small, permissive licence, works without a bundler) and
  the image-shrinking technique (canvas or OffscreenCanvas).
- The polling interval on the import page; the time-estimate formula.
- Whether to remove the dead `CARS_BULK_RUN_MAX_SECONDS` setting or reuse it.
- How the existing `download_status` column relates to the new downloaded
  stamp, as long as today's single-image download keeps working.

## 11. Out of scope

- The mobile web app's move from Netlify to SiteGround (its own plan).
- Mobile app screens for import status and downloads.
- Storing images or ZIPs on the server.
- Roles and permissions; reordering the queue; parallel imports.
- Cross-import download de-duplication.
- AI-assisted filtering (PLAN.md §13).

## 12. Review notes

A fresh reviewer read this document as a builder on 2026-12-23. Its
questions and their resolution:

| Question | Resolution |
|---|---|
| What do the phone app's Run button and `run-chunk` do once cron runs the queries? (The app's loop would stall, and could undo a Cancel.) | `run-chunk` queues and runs nothing; the app polls a read endpoint. Ships in P1 (§6.2) **(my call)** |
| Does the runner retry `failed` queries? (The document contradicted itself.) | No. Only `pending` is claimed; a block puts the interrupted query back to `pending`; Retry failed is manual (§6.1, §6.2) **(my call)** |
| SiteGround's real cron interval and process lifetime; production can't run queries between P1's deploy and the cron's creation | Cron and probe set up before P1 merges (§6.9); defaults set from the measurement; fallbacks in §6.10. Allan chose the SiteGround cron job as the trigger (§5); its interval is read when he creates it (§13). |
| Status of existing imports at migration | Waiting → paused, done → finished without notifications, stuck `running` → `pending` (§6.1) **(my call)** |
| Does Download all include images marked `rejected`? | No; pending and approved only, with the count left out shown (§6.6) **(my call)** |

## 13. Still to find out (in P1, before merge)

- **The shortest interval SiteGround's Cron Jobs page offers.** Allan reads
  it off the page when he creates the cron job (§6.9 step 1). The plans
  assume every minute. If it is longer, the P1 plan's settings step applies
  §6.10.
- **How long SiteGround lets a CLI process live:** measured by the probe
  (§6.9 step 1a).

## 14. Amendments to PLAN.md (done in P6)

- §12 "Still open": "queue worker" is replaced by the cron runner of this
  design, and "save downloads to the `cars` disk" is dropped in favour of
  browser downloads.
- §11 Phase 3 (Jobs & Queues): the unused `RunCarSearchJob`,
  `FetchWikimediaCarImagesForYearJob` and `DownloadCarImagesJob` can be
  deleted in P6 if nothing uses them.
