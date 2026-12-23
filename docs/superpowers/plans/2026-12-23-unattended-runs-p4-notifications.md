# P4 Notifications Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Tell people what the background runner did without them watching:
- a bell notification and an email when an import finishes
- an alert when Wikimedia holds the runner off for too long
- an email to the admin when the runner stops running

**Architecture:**
- Two listeners react to events P1 already fires (`ImportFinished`,
  `WikimediaBlockPersisting`) and send Laravel notifications through
  Filament's database channel (the bell) and SMTP mail.
- A small alerter (`RunnerStallAlerter`) runs from a panel render hook on
  every full page load and emails the admin once per stall.
- Every send is wrapped. A mail failure is written to the pipeline error log
  under a new `notification` context and never reaches the runner or the
  page.
- Every time a person reads is formatted by P1's `DisplayTime`, so it shows
  in the configured display timezone.

**Tech Stack:** Laravel 13.36 (notifications, auto-discovered listeners), Filament 5.10 (database notifications, render hooks), PHPUnit 12 in the `cars-ci-php:8.3` container, Zod 4 + Jest in `mobile/`.

**Spec:** [`docs/superpowers/specs/2026-12-23-unattended-runs-and-browser-downloads-design.md`](../specs/2026-12-23-unattended-runs-and-browser-downloads-design.md), §6.5 (and §6.4 for the stall banner P3 builds)
**Contract:** [`docs/superpowers/plans/2026-12-23-unattended-runs-00-contract.md`](2026-12-23-unattended-runs-00-contract.md). Every class, column and config key named below comes from it. Read both before starting.

## Before you start

1. **P1 must be merged into `main`.** Check that these exist; if any is
   missing, stop and say so:
   ```bash
   git fetch origin
   git show origin/main:app/Events/ImportFinished.php >/dev/null && \
   git show origin/main:app/Events/WikimediaBlockPersisting.php >/dev/null && \
   git show origin/main:app/Services/Runner/RunnerHealth.php >/dev/null && \
   git show origin/main:app/Models/RunnerState.php >/dev/null && \
   git show origin/main:app/Services/Imports/ImportActivity.php >/dev/null && \
   git show origin/main:app/Support/DisplayTime.php >/dev/null && echo "P1 present"
   ```
2. **Branch from `main`.** P4 runs in parallel with P2 and P3:
   `git switch -c feat/p4-notifications origin/main`. `DisplayTime` comes
   from P1; never write your own.
3. **Confirm that P1 owns `runner_states.block_alert_sent_at`.** P1 should set
   it when it fires `WikimediaBlockPersisting` and clear it when the block
   episode ends. P4 relies on "one event per episode" and never writes that
   column:
   ```bash
   grep -rn "block_alert_sent_at" app/
   ```
   If nothing in `app/Services/Runner/` writes it, stop and report it. The
   once-per-episode guarantee would then be missing.
4. **Tests run in Docker.** Host PHP has no `pdo_sqlite`. From the repo root:
   ```bash
   docker run --rm -u "$(id -u):$(id -g)" -v "$PWD":/app -w /app cars-ci-php:8.3 php artisan test --filter=<ClassName>
   ```
   If `docker info` fails, run `systemctl --user start docker-desktop` first.
   Mobile tests run on the host: `cd mobile && npx jest`.
5. **P3 also edits `app/Providers/Filament/AdminPanelProvider.php`**, adding a
   `BODY_START` render hook for the runner banner. Keep **both** hook
   registrations; Filament renders every registration for the same hook.
6. **Merging this branch deploys to SiteGround** and republishes the mobile
   web build (Task 2 touches `mobile/`). Do the **Server steps** at the end
   *before* merging, so the first email has somewhere to go.

## Global Constraints

- **PHP and versions:** PHP 8.3; `laravel/framework` and `filament/*` as
  locked in `composer.lock`; no new Composer or npm packages.
- **No queues:** `QUEUE_CONNECTION=sync` on the server. Notification classes
  do **not** implement `ShouldQueue`, and mail is sent synchronously.
- **A notification failure never propagates.** Every `notify()` and
  `Notification::route()->notify()` call in P4 sits in `try { … } catch
  (Throwable $e)`. The catch calls `ErrorEventLogger::record()` with context
  `ErrorEvent::CONTEXT_NOTIFICATION` (`'notification'`) and the import link
  when there is one.
- **The bell is stored before the mail is attempted:** `via()` lists
  `'database'` **before** `'mail'`. Laravel delivers channels in order and
  stops at the first exception.
- **Admin alert address:** `config('cars-images.admin_alert_email')`, env
  `CARS_ADMIN_ALERT_EMAIL`, default `null`. An empty or whitespace-only value
  is treated as `null`, meaning "send no admin email".
- **Times:** the app runs in UTC. **Every time a person reads**
  (`{finishedAt}`, `{blockedSince}`, `{retryAt}`, `{lastRanAt}` below) is
  rendered with `DisplayTime::moment()`, which uses
  `cars-images.display_timezone` (`CARS_DISPLAY_TIMEZONE`). Durations use
  `DisplayTime::duration()`. Never call `->format()` on a time in P4 code,
  and never append a timezone label of your own.
- **Activity copy (contract):** after the uploader's finish notification is
  sent successfully, record `ImportEvent::TYPE_NOTIFIED` with the message
  `Emailed {name}`.
- **The API stays additive.** The only API-visible change is the new error
  context value `notification`, and the mobile app's schema learns it in the
  same PR (Task 2).
- **Exact copy** (`{x}` = a value; times as above):

| Where | Text |
|---|---|
| Finished, mail subject | `Search finished: {original_filename}` |
| Finished, mail lines | `Your upload {original_filename} has finished searching.` / `Finished {finishedAt}, after {duration}.` (when `started_at` is null: `Finished {finishedAt}.`) / `Queries run: {queries}` / `With images: {with_images} ({images} images)` / `No images: {no_images}` / `Failed: {failed}` |
| Finished, mail action | `Open the import` → import page URL |
| Finished, bell title | `Search finished: {original_filename}` |
| Finished, bell body | `{with_images} with images · {no_images} with no images · {failed} failed` |
| Finished, bell action | `Open` → import page URL |
| Block, mail subject and bell title | `Wikimedia is slowing searches down` |
| Block, body (mail line and bell body) | `Searches have been paused since {blockedSince}. They resume automatically; next try at {retryAt}.` If `retryAt` is null, the second sentence is `They resume automatically.` |
| Block, mail action / bell action | `Open the import` / `Open` → running import page; panel home (`url('/admin')`) when there is none |
| Stall, mail subject | `Background runner has stopped` |
| Stall, mail lines | `The background runner last ran at {lastRanAt}.` (when `lastRanAt` is null: `The background runner has never run.`) / `{waiting} queries are waiting.` / `Check the cron job in SiteGround: Site Tools → Devs → Cron Jobs.` |
| Stall, mail action | `Open the panel` → `url('/admin')` |

- **Import page URL:** `CsvImportResource::getUrl('view', ['record' => $import])`.
  In tests this resolves to `http://localhost/admin/csv-imports/{id}`. In
  production it is built from `APP_URL`, including from the cron CLI.

## Review Focus

1. **SMTP is down or the password is wrong while the runner finishes an
   import.** The runner carries on; the import is `finished`; the bell rows
   exist; exactly one `notification` error event is logged; no `notified`
   activity event is recorded. Pinned in Task 3,
   `test_mail_failure_is_logged_and_not_thrown`.
2. **Times in Rob's timezone, not the server's UTC.** With
   `display_timezone = America/Los_Angeles`, a block that began at
   10:14 UTC reads "02:14" in the email. Pinned in Task 4,
   `test_times_follow_the_display_timezone`.
3. **`CARS_ADMIN_ALERT_EMAIL` is unset or blank.** No admin mail is
   attempted and nothing is logged; the block alert still reaches the
   uploader. Pinned in Task 4 (`test_blank_admin_email_sends_nothing_on_demand`)
   and Task 5 (`test_null_or_blank_admin_email_sends_nothing`).
4. **Two page loads arrive together while the runner is stalled.** Exactly
   one email, because of an atomic claim on `stall_alert_sent_at`. Pinned in
   Task 5, `test_stall_email_is_sent_once_per_stall`.
5. **Retry failed, then the import finishes again.** The uploader is told
   again: once per finish, never zero, never twice for one finish. Pinned in
   Task 3, `test_each_finish_notifies_exactly_once`.

---

### Task 1: The bell (notifications table, panel switch)

**Files:**
- Create: `database/migrations/2026_12_23_140000_create_notifications_table.php` (generated, then renamed)
- Modify: `app/Providers/Filament/AdminPanelProvider.php` (the `panel()` chain)
- Test: `tests/Feature/Notifications/DatabaseNotificationsPanelTest.php`

**Interfaces:**
- Consumes: nothing.
- Produces: the `notifications` table; `Filament::getPanel('admin')->hasDatabaseNotifications() === true`.

- [ ] **Step 1: Write the failing test**

```php
namespace Tests\Feature\Notifications;

class DatabaseNotificationsPanelTest extends TestCase   // uses RefreshDatabase
{
    public function test_admin_panel_has_database_notifications_enabled(): void
    {
        $this->assertTrue(Filament::getPanel('admin')->hasDatabaseNotifications());
    }

    public function test_notifications_table_exists(): void
    {
        $this->assertTrue(Schema::hasTable('notifications'));
    }

    public function test_dashboard_still_renders(): void
    {
        $this->actingAs(User::factory()->create())->get('/admin')->assertOk();
    }
}
```

- [ ] **Step 2: Run it and watch it fail.** `--filter=DatabaseNotificationsPanelTest`
  → the first two fail.
- [ ] **Step 3: Generate the migration** in the container
  (`php artisan make:notifications-table`), then rename the file to
  `2026_12_23_140000_create_notifications_table.php` so it sorts after P1's
  migrations. Add `->databaseNotifications()` to the panel chain.
  Keep the default 30-second polling; set no other options.
- [ ] **Step 4: Run it and watch it pass.** All three pass.
- [ ] **Step 5: Commit.** `feat(notifications): switch on the panel bell`

---

### Task 2: A `notification` error context, on both sides of the API

The pipeline error log is where a failed email must show up, and none of the
five existing contexts fits. The mobile app parses contexts with a strict Zod
4 enum, including an exhaustive `z.record(ErrorContextSchema, …)` in
`HealthSummarySchema`, and `PipelineHealthSummary` emits one key per declared
context. So the mobile schema must learn the value in the same PR, or the
app's Health tab fails to parse.

**Files:**
- Modify: `app/Models/ErrorEvent.php`:
  - add the constant `CONTEXT_NOTIFICATION = 'notification'`
  - add it to `contexts()` with the label `'Notification'`, last
  - add it to `contextChartColor()` with a hex not already used there
  - `contextColor()` keeps its `gray` default
- Modify: `tests/Feature/Api/HealthTest.php:46`: add `'notification' => 0` to the expected `errors_by_context_last_7d`
- Modify: `mobile/src/api/schemas.ts`: append `'notification'` to `ErrorContextSchema`
- Modify: `mobile/src/format/errorContext.ts`: add `notification: 'Notification'` to `CONTEXT_LABELS`
- Regenerate: `mobile/src/api/__fixtures__/*.json`
- Test: `tests/Feature/ErrorEventContextsTest.php`; a Jest test beside the existing `errorContext` / schema tests (locate with `ls mobile/src/format/__tests__ mobile/src/api/__tests__`)

**Interfaces:**
- Consumes: nothing.
- Produces: `ErrorEvent::CONTEXT_NOTIFICATION`, used by Tasks 3–5.

- [ ] **Step 1: Write the failing tests**

```php
public function test_notification_is_a_declared_context(): void
{
    $this->assertSame('notification', ErrorEvent::CONTEXT_NOTIFICATION);
    $this->assertSame('Notification', ErrorEvent::contexts()['notification']);
    $this->assertSame('notification', array_key_last(ErrorEvent::contexts()));
}
```
```ts
it('knows the notification context', () => {
  expect(ErrorContextSchema.parse('notification')).toBe('notification');
  expect(contextLabel('notification')).toBe('Notification');
});
```

- [ ] **Step 2: Run them and watch them fail.**
  `--filter=ErrorEventContextsTest`, and `cd mobile && npx jest errorContext`.
- [ ] **Step 3: Make the PHP, schema and label edits listed above.**
- [ ] **Step 4: Regenerate the contract fixtures and rerun everything.**
  ```bash
  docker run --rm -u "$(id -u):$(id -g)" -e UPDATE_CONTRACT_FIXTURES=1 -v "$PWD":/app -w /app cars-ci-php:8.3 php artisan test --filter=ContractFixturesTest
  docker run --rm -u "$(id -u):$(id -g)" -v "$PWD":/app -w /app cars-ci-php:8.3 php artisan test --filter='ErrorEventContextsTest|HealthTest|ContractFixturesTest|PipelineSeriesTest|ErrorEventLoggerTest'
  cd mobile && npx jest && npm run typecheck && npm run lint
  ```
  Expected: all green. `git diff mobile/src/api/__fixtures__` should show only
  the new `notification` key in `health.json`.
- [ ] **Step 5: Commit.** `feat(errors): add a notification context the app understands`

---

### Task 3: Import finished → bell for everyone, email for the uploader

**Files:**
- Create: `app/Notifications/ImportFinishedNotification.php`
- Create: `app/Listeners/SendImportFinishedNotifications.php` (auto-discovered: `handle(ImportFinished $event): void`)
- Test: `tests/Feature/Notifications/ImportFinishedNotificationTest.php`

**Interfaces:**
- Consumes (P1):
  - `App\Events\ImportFinished` (`public CsvImport $import`)
  - `ImportActivity::record(CsvImport $import, string $type, string $message, array $details = [], ?User $user = null)`
  - `ImportEvent::TYPE_NOTIFIED`
  - `CsvImport` `started_at` / `finished_at`
- Consumes (P1): `DisplayTime::moment(?CarbonInterface $at): string`, `DisplayTime::duration(int $seconds): string`.
- Consumes (existing):
  - `ImportCoverage::for(int $importId): ?array`, with keys `total`, `failed`, `with_images`, `no_images`
  - `ErrorEventLogger::record(string $context, Throwable|string $problem, array $links = [], …)`
  - `CsvImportResource::getUrl('view', ['record' => $import])`
- Produces: `ImportFinishedNotification::__construct(public CsvImport $import, public array $totals)`:
  - `$totals` is `array{queries:int, with_images:int, no_images:int, failed:int, images:int}`
  - `via(object $notifiable): array` returns `['database', 'mail']` when the
    notifiable is the import's uploader (`$notifiable->id === $import->imported_by`),
    otherwise `['database']`
  - `toMail()` and `toDatabase()` (the latter returns Filament's
    `Notification::make()…->getDatabaseMessage()`)

- [ ] **Step 1: Write the failing tests.** Build fixtures the way
  `tests/Feature/ErrorEventLoggerTest.php` does (its `import()` / `search()`
  helpers). The import is `sample.csv`, uploaded by A, with:
  - `started_at = 2026-12-23 13:03 UTC` and `finished_at = 2026-12-24 08:40 UTC`
  - four searches: two completed holding 3 `car_images` between them, one
    completed with no images, one failed

  A second user B exists.

```php
public function test_uploader_gets_bell_and_email_others_get_bell(): void
{
    Notification::fake();
    event(new ImportFinished($import));

    $totals = ['queries' => 4, 'with_images' => 2, 'no_images' => 1, 'failed' => 1, 'images' => 3];
    Notification::assertSentTo($a, ImportFinishedNotification::class,
        fn ($n, array $channels) => $channels === ['database', 'mail'] && $n->totals === $totals);
    Notification::assertSentTo($b, ImportFinishedNotification::class,
        fn ($n, array $channels) => $channels === ['database']);
    Notification::assertCount(2);
    $this->assertSame(1, ImportEvent::where('type', ImportEvent::TYPE_NOTIFIED)
        ->where('message', "Emailed {$a->name}")->count());
}

public function test_mail_and_bell_content(): void
{
    $n = new ImportFinishedNotification($import, $totals);
    $mail = $n->toMail($a);
    $this->assertSame('Search finished: sample.csv', $mail->subject);
    $this->assertContains('Finished '.DisplayTime::moment($import->finished_at)
        .', after '.DisplayTime::duration(70620).'.', $mail->introLines);   // 13:03 → 08:40 next day = 19 h 37 min
    $this->assertContains('With images: 2 (3 images)', $mail->introLines);
    $this->assertSame("http://localhost/admin/csv-imports/{$import->id}", $mail->actionUrl);
    $this->assertSame('Search finished: sample.csv', $n->toDatabase($a)['title']);
    $this->assertSame('2 with images · 1 with no images · 1 failed', $n->toDatabase($a)['body']);
}

public function test_each_finish_notifies_exactly_once(): void
{
    Notification::fake();
    event(new ImportFinished($import));
    Notification::assertSentToTimes($a, ImportFinishedNotification::class, 1);
    event(new ImportFinished($import));          // Retry failed → finished again
    Notification::assertSentToTimes($a, ImportFinishedNotification::class, 2);
}

public function test_mail_failure_is_logged_and_not_thrown(): void
{
    $this->app->instance(MailChannel::class, Mockery::mock(MailChannel::class)
        ->shouldReceive('send')->andThrow(new TransportException('SMTP down'))->getMock());

    event(new ImportFinished($import));            // must not throw

    $this->assertSame(1, DatabaseNotification::where('notifiable_id', $a->id)->count());
    $this->assertSame(1, DatabaseNotification::where('notifiable_id', $b->id)->count());
    $this->assertSame(1, ErrorEvent::where('context', 'notification')
        ->where('csv_import_id', $import->id)->count());
    $this->assertSame(0, ImportEvent::where('type', ImportEvent::TYPE_NOTIFIED)->count());
}

public function test_listener_is_registered(): void
{
    Event::fake();
    Event::assertListening(ImportFinished::class, SendImportFinishedNotifications::class);
}
```

- [ ] **Step 2: Run them and watch them fail.** `--filter=ImportFinishedNotificationTest`.
- [ ] **Step 3: Implement both classes.** The listener does this, in order:
  1. Computes `$totals` once:
     - `queries` = coverage `total`
     - `with_images`, `no_images`, `failed` come from coverage
     - `images` = the count of `car_images` whose `search` belongs to the import
  2. Sends to **every other user** one at a time, each in its own
     try/catch. These are database only, so this can't be blocked by mail.
  3. Sends to the **uploader** in a try/catch. On success it records
     `TYPE_NOTIFIED` `Emailed {name}` with `$user` = the uploader. On failure
     it logs `CONTEXT_NOTIFICATION` with `links: ['csv_import_id' => …]` and
     `message: "Finish email to {name} failed"`.

  Use the copy table in Global Constraints; the duration is
  `finished_at - started_at` in seconds. The bell notification uses
  Filament's `->success()` look and an action named `open` with the label
  `Open`.
- [ ] **Step 4: Run them and watch them pass.**
- [ ] **Step 5: Commit.** `feat(notifications): tell the uploader when an import finishes`

---

### Task 4: Wikimedia block persisting → uploader and admin

**Files:**
- Modify: `config/cars-images.php`: add `'admin_alert_email' => env('CARS_ADMIN_ALERT_EMAIL')`, in a new "Notifications" section
- Modify: `.env.example`:
  - add `CARS_ADMIN_ALERT_EMAIL=` with a one-line comment
  - add commented SMTP example lines (`# MAIL_MAILER=smtp`, `# MAIL_HOST=`, `# MAIL_PORT=465`) under the existing `MAIL_*` block
- Create: `app/Notifications/WikimediaBlockPersistingNotification.php`
- Create: `app/Listeners/SendBlockPersistingNotifications.php` (`handle(WikimediaBlockPersisting $event): void`)
- Create: `app/Support/AdminAlertEmail.php`, a one-method helper also used by Task 5
- Test: `tests/Feature/Notifications/BlockPersistingNotificationTest.php`

**Interfaces:**
- Consumes (P1):
  - `WikimediaBlockPersisting` (`public CarbonImmutable $blockedSince`, `public ?CsvImport $runningImport`)
  - `RunnerHealth::blockedUntil(): ?CarbonImmutable`
- Consumes (P1): `DisplayTime::moment()`.
- Produces:
  - `AdminAlertEmail::get(): ?string`, which trims and turns `''` into `null`
  - `WikimediaBlockPersistingNotification::__construct(public CarbonImmutable $blockedSince, public ?CarbonImmutable $retryAt, public ?CsvImport $runningImport)`:
    - `via()` returns `['database', 'mail']` for a `User`
    - `via()` returns `['mail']` for an `AnonymousNotifiable`

- [ ] **Step 1: Write the failing tests.**

```php
public function test_uploader_gets_bell_and_mail_and_admin_gets_mail(): void
{
    config(['cars-images.admin_alert_email' => 'admin@example.test']);
    Notification::fake();
    event(new WikimediaBlockPersisting(CarbonImmutable::parse('2026-12-24 02:14', 'UTC'), $import));

    Notification::assertSentTo($uploader, WikimediaBlockPersistingNotification::class,
        fn ($n, $channels) => $channels === ['database', 'mail']);
    Notification::assertSentOnDemand(WikimediaBlockPersistingNotification::class,
        fn ($n, $channels, $notifiable) => $notifiable->routes['mail'] === 'admin@example.test');
    Notification::assertCount(2);
}

public function test_blank_admin_email_sends_nothing_on_demand(): void   // run for null and '  '
{   /* … */ Notification::assertCount(1); /* uploader only */ }

public function test_admin_address_equal_to_uploader_is_emailed_once(): void
{   /* admin_alert_email = strtoupper($uploader->email) */ Notification::assertCount(1); }

public function test_no_running_import_still_alerts_admin(): void
{   /* runningImport null */ Notification::assertCount(1); /* on-demand only */ }

public function test_body_uses_display_time_for_both_times(): void
{
    $since = CarbonImmutable::parse('2026-12-24 02:14', 'UTC');
    $retry = CarbonImmutable::parse('2026-12-24 02:29', 'UTC');
    $n = new WikimediaBlockPersistingNotification($since, $retry, $import);
    $this->assertSame('Searches have been paused since '.DisplayTime::moment($since)
        .'. They resume automatically; next try at '.DisplayTime::moment($retry).'.',
        $n->toDatabase($uploader)['body']);
    // retryAt null → '… since {moment}. They resume automatically.'
}

public function test_times_follow_the_display_timezone(): void
{
    config(['cars-images.display_timezone' => 'America/Los_Angeles']);
    $n = new WikimediaBlockPersistingNotification(
        CarbonImmutable::parse('2026-12-24 10:14', 'UTC'), null, $import);
    $this->assertStringContainsString('02:14', $n->toDatabase($uploader)['body']);   // PST = UTC−8
    $this->assertStringNotContainsString('10:14', $n->toDatabase($uploader)['body']);
}

public function test_mail_failure_is_logged_and_not_thrown(): void   // MailChannel mock as in Task 3
{   /* event does not throw; one ErrorEvent context 'notification' linked to the import */ }
```

- [ ] **Step 2: Run them and watch them fail.** `--filter=BlockPersistingNotificationTest`.
- [ ] **Step 3: Implement the config key, the helper, the notification and
  the listener.**
  - `retryAt` is `RunnerHealth::blockedUntil()`, read when the listener runs.
  - The uploader is notified only when `runningImport` is not null.
  - The admin is notified only when `AdminAlertEmail::get()` is not null
    **and** differs, case-insensitively, from the uploader's email.
  - Each send has its own try/catch, logging `CONTEXT_NOTIFICATION`.
  - The listener does **not** touch `block_alert_sent_at`; P1 owns
    once-per-episode.
- [ ] **Step 4: Run them and watch them pass.**
- [ ] **Step 5: Commit.** `feat(notifications): alert when Wikimedia holds the runner off`

---

### Task 5: Runner stopped → one admin email per stall

**Files:**
- Create: `app/Notifications/RunnerStalledNotification.php`
- Create: `app/Services/Runner/RunnerStallAlerter.php`
- Modify: `app/Providers/Filament/AdminPanelProvider.php`: add a second
  `->renderHook(PanelsRenderHook::BODY_START, …)` whose closure calls
  `app(RunnerStallAlerter::class)->check()` and returns `''`
- Test: `tests/Feature/Notifications/RunnerStallAlerterTest.php`

**Interfaces:**
- Consumes (P1):
  - `RunnerHealth::isStalled(): bool`, `lastRanAt(): ?CarbonImmutable`, `waitingCount(): int`
  - `RunnerState::current(): self`, with the column `stall_alert_sent_at`
  - `config('cars-images.runner_stale_minutes')`, which is 10
- Consumes (P1): `DisplayTime::moment()`.
- Consumes (Task 4): `AdminAlertEmail::get()`.
- Produces:
  - `RunnerStallAlerter::check(): void`, the contract signature
  - `RunnerStalledNotification::__construct(public ?CarbonImmutable $lastRanAt, public int $waiting)`, with `via()` returning `['mail']`

- [ ] **Step 1: Write the failing tests.** "Stalled" fixture: a `queued`
  import with one `pending` search, and `RunnerState::current()` updated to
  `last_ran_at = now()->subMinutes(11)`. "Healthy": the same, but with
  `last_ran_at = now()->subMinute()`. Admin email `admin@example.test`.

```php
public function test_stall_email_is_sent_once_per_stall(): void
{
    Notification::fake();
    app(RunnerStallAlerter::class)->check();
    app(RunnerStallAlerter::class)->check();          // second page load
    Notification::assertSentOnDemandTimes(RunnerStalledNotification::class, 1);
    $this->assertNotNull(RunnerState::current()->stall_alert_sent_at);
}

public function test_recovery_clears_the_flag_and_a_new_stall_alerts_again(): void
{   // stalled → check (1 sent) → healthy → check (flag null) → stalled → check → 2 sent
}

public function test_healthy_runner_sends_nothing(): void
{   Notification::assertNothingSent(); }

public function test_null_or_blank_admin_email_sends_nothing(): void   // null and '   '
{   Notification::assertNothingSent();
    $this->assertNull(RunnerState::current()->stall_alert_sent_at); }

public function test_mail_failure_is_logged_once_and_not_retried_each_page_load(): void
{   // MailChannel mock throws; check() twice → 1 ErrorEvent 'notification'; flag stays set
}

public function test_check_never_throws(): void
{
    $this->app->instance(RunnerHealth::class, Mockery::mock(RunnerHealth::class)
        ->shouldReceive('isStalled')->andThrow(new RuntimeException('db gone'))->getMock());
    app(RunnerStallAlerter::class)->check();          // no exception
    $this->assertSame(1, ErrorEvent::where('context', 'notification')->count());
}

public function test_stall_mail_copy(): void
{
    $at = CarbonImmutable::parse('2026-12-23 14:05', 'UTC');
    $this->assertContains('The background runner last ran at '.DisplayTime::moment($at).'.',
        (new RunnerStalledNotification($at, 3))->toMail(new AnonymousNotifiable)->introLines);
    $this->assertContains('The background runner has never run.',
        (new RunnerStalledNotification(null, 3))->toMail(new AnonymousNotifiable)->introLines);
    // '3 queries are waiting.'
}

public function test_panel_page_load_runs_the_check(): void
{
    Notification::fake();
    $this->actingAs(User::factory()->create())->get('/admin')->assertOk();
    Notification::assertSentOnDemandTimes(RunnerStalledNotification::class, 1);
}
```

- [ ] **Step 2: Run them and watch them fail.** `--filter=RunnerStallAlerterTest`.
- [ ] **Step 3: Implement `check()`.** It is wrapped as a whole in
  `try { … } catch (Throwable $e) { log CONTEXT_NOTIFICATION }` and does:

```php
// When stalled and an address exists, claim the alert atomically,
// then send; the claim stays even if sending fails (one attempt per stall).
RunnerState::current();                                         // ensure row 1 exists
if (! $health->isStalled()) {
    RunnerState::whereKey(1)->whereNotNull('stall_alert_sent_at')->update(['stall_alert_sent_at' => null]);
    return;
}
if (($email = AdminAlertEmail::get()) === null) return;
$claimed = RunnerState::whereKey(1)->whereNull('stall_alert_sent_at')
    ->update(['stall_alert_sent_at' => now()]) === 1;
if ($claimed) { /* try: Notification::route('mail', $email)->notify(new RunnerStalledNotification(...)); catch: log */ }
```

  Then register the `BODY_START` hook. If P3's banner hook is already in the
  chain, keep both.
- [ ] **Step 4: Run them and watch them pass.**
- [ ] **Step 5: Commit.** `feat(notifications): email the admin when the runner stops`

---

### Task 6: Full verification and the pull request

**Files:** none new.

- [ ] **Step 1: Run the whole PHP suite and Pint in the container.**
  ```bash
  docker run --rm -u "$(id -u):$(id -g)" -v "$PWD":/app -w /app cars-ci-php:8.3 php artisan test
  docker run --rm -u "$(id -u):$(id -g)" -v "$PWD":/app -w /app cars-ci-php:8.3 vendor/bin/pint --test
  ```
  Expected: 0 failures; Pint clean.
- [ ] **Step 2: Run the mobile checks.**
  `cd mobile && npx jest && npm run typecheck && npm run lint`. Expected: green.
- [ ] **Step 3: Smoke-test locally on the Docker dev stack** (optional, if
  it's running). Use `MAIL_MAILER=log`, finish a one-query import, and see
  the mail in `storage/logs/laravel.log` and the bell count in the panel
  topbar.
- [ ] **Step 4: Rebase onto the latest `main`** (P2 and P3 may have
  merged; keep P3's banner hook beside P4's), rerun Step 1, push, and open
  the PR against `main`. List the
  server steps below in the PR body, under "Before merging".
- [ ] **Step 5: Do the Server steps, then merge.**

---

## Server steps (SiteGround), before merging

Allan logs in and does these. Times are approximate.

1. **Create the sending mailbox** (about 3 minutes):
   - Site Tools → **Email → Accounts** → *Create New Email Account*, name
     `no-reply`, domain `artworkwebsite.com`, strong password (keep it for
     step 3).
   - If this site's Site Tools does not offer `artworkwebsite.com` as a
     domain, create the account in the Site Tools of the
     **artworkwebsite.com** site instead. The mailbox works from either.
2. **Read the SMTP settings:** on the same page, the ⋮ (actions) menu next to
   the new account → **Mail Configuration**. Note the **outgoing (SMTP)
   server** and the **SSL/TLS port**, usually 465.
3. **Edit the server `.env`** in
   `~/www/cars-search.artworkwebsite.com/cars-images-api/.env`, through SSH
   (`nano`) or Site Tools → **Site → File Manager**. Add or replace:
   ```
   MAIL_MAILER=smtp
   MAIL_HOST=<outgoing server from step 2>
   MAIL_PORT=465
   MAIL_USERNAME=no-reply@artworkwebsite.com
   MAIL_PASSWORD="<the mailbox password>"
   MAIL_FROM_ADDRESS="no-reply@artworkwebsite.com"
   MAIL_FROM_NAME="Cars Images"
   CARS_ADMIN_ALERT_EMAIL=<Allan's own address>
   ```
   - Leave `MAIL_SCHEME` out. With port 465, Laravel switches to `smtps` by
     itself (`MailManager`, verified).
   - `CARS_DISPLAY_TIMEZONE` belongs to P1's server steps. If it isn't set
     yet, times in emails show in UTC.
4. **Rebuild the config cache** (over SSH, in the app directory, with the
   same PHP 8.3 the deploy uses; `php -v` must say 8.3, otherwise use
   `/usr/local/php83/bin/php`):
   ```bash
   cd ~/www/cars-search.artworkwebsite.com/cars-images-api && php artisan config:cache
   ```
5. **Send a test email** (replace the address):
   ```bash
   php artisan tinker --execute='Illuminate\Support\Facades\Mail::raw("SMTP test from cars-search", function ($m) { $m->to("YOUR_ADDRESS")->subject("Cars Images SMTP test"); });'
   ```
   It should arrive within a minute. If it lands in spam, check Site Tools →
   **Email → Authentication** and make sure SPF and DKIM are on for
   `artworkwebsite.com`.
6. **Merge the PR.** The deploy runs `migrate --force` (the notifications
   table) and `config:cache`.
7. **After the deploy:** open the panel and confirm the bell icon is in the
   top bar. The next import to finish emails its uploader.

## Self-review

- **Spec §6.5 coverage:**
  - bell: Task 1
  - finished, uploader bell + mail, others bell, with totals and a link: Task 3
  - blocked too long, uploader + admin, once per episode (guard owned by P1, checked in Before you start): Task 4
  - runner stopped, admin email at most once per stall, checked on panel page load, with the stated limitation: Task 5
  - SMTP through a SiteGround mailbox, synchronous, failure logged and never stopping the runner: Global Constraints and Tasks 3–5, server steps
  - contract `TYPE_NOTIFIED` copy: Task 3
  - user-facing times through `DisplayTime`: Global Constraints and Tasks 3–5
- **Names checked against the contract:**
  - `ImportFinished`, `WikimediaBlockPersisting`, `RunnerHealth`
    (`isStalled`/`lastRanAt`/`waitingCount`/`blockedUntil`)
  - `RunnerState::current()`, `stall_alert_sent_at`, `ImportActivity::record`
  - `ImportEvent::TYPE_NOTIFIED`, `RunnerStallAlerter::check(): void`
  - the three notification class names, `admin_alert_email` /
    `CARS_ADMIN_ALERT_EMAIL`
  - `DisplayTime::moment/duration` (static, P1)
- **Additions beyond the contract** (reported to the parent):
  - `ErrorEvent::CONTEXT_NOTIFICATION` and the mobile schema change (Task 2)
  - the `App\Support\AdminAlertEmail` helper (Task 4)
