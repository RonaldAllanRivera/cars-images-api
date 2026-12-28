<?php

return [
    // The zone people read times in; the app itself stays in UTC.
    'display_timezone' => env('CARS_DISPLAY_TIMEZONE', 'UTC'),

    /*
    |--------------------------------------------------------------------------
    | CSV Import
    |--------------------------------------------------------------------------
    */

    'csv_import_max_combos' => env('CSV_IMPORT_MAX_COMBOS', 1000),

    'csv_import_default_images_per_year' => env('CSV_IMPORT_DEFAULT_IMAGES_PER_YEAR', 5),

    /*
    | Max size of the uploaded CSV file, in kilobytes. Kept here rather than
    | inline on the form so the upload rule and the note shown to the admin
    | read the same number and cannot drift apart.
    */
    'csv_import_max_upload_kb' => env('CSV_IMPORT_MAX_UPLOAD_KB', 5120),

    /*
    | Ceiling on the Wikimedia API image downloads a single CSV may commit us
    | to: unique queries x csv_import_default_images_per_year.
    |
    | Why this exists as its own cap. The combo cap above bounds the number of
    | QUERIES; it says nothing about the number of IMAGES those queries fetch.
    | At the defaults, 1,000 queries x 5 images = 5,000 downloads, which the
    | run then paces at bulk_run_sleep_seconds_between_queries (~17 min of
    | continuous running) and which leave the app only via bulk_download_max_images
    | per ZIP (~50 separate downloads). Raising csv_import_default_images_per_year
    | multiplies all three at once, and without this cap that increase would be
    | discovered part-way through a long run rather than at upload time.
    |
    | The default is deliberately the product of the two caps above it, so
    | out of the box this rejects nothing the combo cap would have allowed.
    | Raise it only alongside the pacing and download limits it depends on.
    */
    'csv_import_max_projected_images' => env('CSV_IMPORT_MAX_PROJECTED_IMAGES', 5000),

    /*
    |--------------------------------------------------------------------------
    | Pipeline error log
    |--------------------------------------------------------------------------
    |
    | How long a recorded failure is kept. Nothing prunes on a schedule: there
    | is no cron on shared hosting, so rows go when `error-events:prune` is run
    | by hand or from the Prune action on the log page.
    */
    'error_log_retention_days' => env('ERROR_LOG_RETENTION_DAYS', 30),

    /*
    | Ceiling on the events stored against a single CSV import.
    |
    | Every rejected row and every failed query logs a row, so one bad upload
    | could otherwise write thousands. Past this count the import records a
    | single "further errors suppressed" notice and stops. The count is taken
    | from the database on each write, because a bulk run is chunked across
    | separate Livewire requests and an in-memory tally would reset with each.
    */
    'error_log_max_events_per_import' => env('ERROR_LOG_MAX_EVENTS_PER_IMPORT', 500),

    /*
    |--------------------------------------------------------------------------
    | Bulk run pacing
    |--------------------------------------------------------------------------
    */

    'bulk_run_max_queries_per_chunk' => env('CARS_BULK_RUN_MAX_QUERIES', 50),

    'bulk_run_max_seconds_per_chunk' => env('CARS_BULK_RUN_MAX_SECONDS', 50),

    /*
     | Wall-clock budget for one auto-driven chunk. Much shorter than the
     | manual chunk above: the browser polls for the next one immediately, so
     | a short chunk costs nothing but makes the progress bar and the estimate
     | move often enough to read as live rather than stuck.
     */
    'bulk_run_auto_chunk_seconds' => env('CARS_BULK_RUN_AUTO_CHUNK_SECONDS', 10),

    'bulk_run_sleep_seconds_between_queries' => env('CARS_BULK_RUN_SLEEP_SECONDS', 1),

    /*
    |--------------------------------------------------------------------------
    | Background runner
    |--------------------------------------------------------------------------
    */

    // Seconds one run may keep starting queries. Keep it below the cron interval.
    'runner_max_seconds' => env('CARS_RUNNER_MAX_SECONDS', 50),

    // Added to the budget above to get the lock's lifetime, so a killed run frees it.
    'runner_lock_extra_seconds' => env('CARS_RUNNER_LOCK_EXTRA_SECONDS', 300),

    // A query still running after this many minutes goes back to pending.
    'runner_stale_claim_minutes' => env('CARS_RUNNER_STALE_CLAIM_MINUTES', 5),

    // With work waiting, a heartbeat older than this many minutes means the runner has stalled.
    'runner_stale_minutes' => env('CARS_RUNNER_STALE_MINUTES', 10),

    // Days an earlier import's result may be copied instead of asking Wikimedia again.
    'reuse_days' => env('CARS_REUSE_DAYS', 30),

    // Minutes to wait after a Wikimedia block that names no retry time.
    'block_default_minutes' => env('CARS_BLOCK_DEFAULT_MINUTES', 15),

    // Hours a block must last before someone is told.
    'block_alert_hours' => env('CARS_BLOCK_ALERT_HOURS', 3),

    /*
    |--------------------------------------------------------------------------
    | Bulk download image sizing
    |--------------------------------------------------------------------------
    |
    | Maximum width (in pixels) for images placed in the bulk-download ZIP.
    | Images are downloaded at full resolution from Wikimedia and then
    | resized DOWN to this width on our own server (GD), re-encoded as JPEG.
    |
    | Why server-side resizing instead of Wikimedia's thumbnail CDN:
    | Wikimedia blocks on-demand thumbnail generation from datacenter /
    | shared-hosting IPs (every /thumb/ URL returns HTTP 400 from the
    | SiteGround server), so we cannot rely on its thumbnails in production.
    | Resizing locally works regardless of host.
    |
    | Common choices:
    |   1280  - typical web content width, smallest files
    |   1600  - default; good size/quality balance
    |   1920  - full-HD, sharper but larger
    |
    | Future options to consider (not implemented):
    |   - WebP output for further savings (GD WebP support is available)
    |   - a per-download width chosen in the UI
    |   - applying the same resize to the single-image download
    |
    */
    'download_max_width' => env('CARS_DOWNLOAD_MAX_WIDTH', 1600),

    'download_jpeg_quality' => env('CARS_DOWNLOAD_JPEG_QUALITY', 82),

    /*
    | Max images per bulk ZIP download. The ZIP is built synchronously in a
    | single web request (fetch + resize each image), so on shared hosting a
    | large selection would exceed the web request timeout. Selections above
    | this are rejected with a "select fewer" notice rather than timing out.
    | Raise it only if the host allows long-running web requests.
    */
    'bulk_download_max_images' => env('CARS_BULK_DOWNLOAD_MAX_IMAGES', 100),

    /*
    |--------------------------------------------------------------------------
    | JSON API
    |--------------------------------------------------------------------------
    |
    | POST /api/v1/searches runs the search inside the HTTP request - there is
    | no queue worker on shared hosting - so it must finish inside PHP's
    | max_execution_time. These caps bound what one API call may ask for. The
    | admin panel keeps its own, wider limits; a search too big for the API
    | is still available from the panel.
    */

    'api_search_max_year_span' => env('API_SEARCH_MAX_YEAR_SPAN', 3),

    'api_search_max_images_per_year' => env('API_SEARCH_MAX_IMAGES_PER_YEAR', 5),
];
