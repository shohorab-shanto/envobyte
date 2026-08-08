# Background Contact Import System (Envobyte Ltd. Technical Assignment)

This repository contains the redesigned **Background Contact Import System** for Monica CRM, implemented as part of the Envobyte Ltd. Technical Assignment on branch `envobyte-assignment`.

---

## 1. Setup Instructions

1. **Clone & Checkout Branch**
   ```bash
   git clone https://github.com/monicahq/monica.git
   cd monica
   git checkout envobyte-assignment
   ```

2. **Install Dependencies**
   ```bash
   composer install
   ```

3. **Configure Environment & Generate Key**
   ```bash
   cp .env.example .env
   php artisan key:generate
   ```

4. **Run Database Migrations**
   ```bash
   touch database/database.sqlite database/database-test.sqlite
   php artisan migrate --force
   php artisan migrate --database=testing --force
   ```

5. **Run Application & Queue Worker**
   ```bash
   php artisan serve
   php artisan queue:work
   ```

---

## 2. Existing-Flow Analysis

### How the Existing Import & Contact Flow Works
- Contact creation in Monica CRM is domain-driven using `App\Domains\Contact\ManageContact\Services\CreateContact`, extending `App\Services\BaseService`.
- Prior import flows processed contacts directly within HTTP requests, causing web server timeouts, memory spikes, and total request failure whenever an unhandled row error occurred.

### Reused & Modified Components
- **Reused `CreateContact` Service**: Validates account scoping, permissions, and creates `Contact` records alongside `ContactFeedItem` feed events.
- **Reused `ApiController` & Sanctum Middleware**: Extended `ApiController` for API endpoints (`POST /api/import`, `GET /api/import/{id}`), enforcing `auth:sanctum` authentication and account isolation.
- **Added `ImportJob` & `ImportError` Models**: Schema and Eloquent models for tracking background job status, chunk metrics, and per-row isolated validation errors.
- **Added `ProcessContactImportJob`**: Queued job for stream parsing, transactional chunking, and retry safety.

### Important Assumptions
1. CSV files contain a header row. Headers are case-insensitive and snake_case normalized (`first_name`, `last_name`, `email`, `nickname`, `phone`, etc.).
2. At least one identifying name field (`first_name`, `last_name`, `nickname`, or `name`) is required per CSV row.
3. If no `vault_id` is specified during import initiation, the import defaults to the authenticated user's primary/default vault.

---

## 3. Implementation Approach

### Endpoints
- **`POST /api/import`**: Validates uploaded CSV file, stores file securely in non-public storage (`storage/app/imports`), creates an `import_jobs` record with status `pending`, dispatches `ProcessContactImportJob`, and immediately returns HTTP 201 Created.
- **`GET /api/import/{id}`**: Enforces authentication & account scoping. Returns real-time status (`pending`, `processing`, `completed`, `failed`), progress percentage (`progress_pct`), row counts (`total_rows`, `processed_rows`, `failed_rows`), and timestamps (`started_at`, `completed_at`).

### Memory-Efficient Background Processing
- Utilizes `fgetcsv` stream parsing inside `ProcessContactImportJob` to stream rows line-by-line without loading large files entirely into RAM.
- Rows are processed in configurable chunks of 50.

### Per-Row Error Isolation
- Each row is validated independently.
- If a row fails validation or encounters an exception during contact creation:
  - An error log is recorded in `import_errors` (`import_job_id`, `row_number`, `errors`, `row_data`).
  - `$importJob->failed_rows` is incremented.
  - The job continues processing subsequent rows without aborting the entire file.
- If all rows fail (0 contacts imported), overall status becomes `failed`. If at least 1 contact succeeds, overall status completes as `completed`.

---

## 4. Basic Retry Safety

### Job Failure & Crash Handling
- If a queued job crashes mid-processing (e.g. timeout or worker restart), Laravel retries the job.
- Each 50-row chunk executes inside an explicit database transaction (`DB::transaction()`).
- If a crash occurs midway through a chunk, the current transaction rolls back cleanly, leaving `$importJob->processed_rows` updated only up to the last committed chunk.

### Idempotency Strategy
- Upon retry, `ProcessContactImportJob` reads `$importJob->processed_rows` from the database.
- The stream parser skips the first `$importJob->processed_rows` lines, picking up exactly from where the last committed chunk finished.
- Successfully committed contacts from prior attempts are never re-processed or duplicated.

### Limitations in Current Approach
- If a row passes validation and contact creation succeeds but the process crashes before the chunk transaction finishes, that uncommitted chunk rolls back and is re-attempted cleanly on retry.
- Standard unique constraints on contacts (e.g. distant UUIDs) prevent duplicate DB entries if external identifiers are provided.

---

## 5. Answers to Technical Questions

1. **How would you detect that an import has remained in `processing` for an unusually long time?**
   - Implement a scheduled monitoring command (e.g. `php artisan import:monitor-stuck`) running periodically (e.g., every 5-10 minutes). It queries `import_jobs` where `status = 'processing'` and `updated_at < NOW() - INTERVAL 15 MINUTE`. If detected, trigger an alert via Sentry/Slack and mark the job as `failed` with a timeout message.

2. **How would you allow a user to cancel a running import?**
   - Provide a `POST /api/import/{id}/cancel` endpoint that sets `import_jobs.status` to `cancelled`. Inside `ProcessContactImportJob`, call `$importJob->refresh()` before processing each 50-row chunk. If the status is `cancelled`, close the file stream, log cancellation, and exit gracefully.

3. **How would you handle two uploads of the same file?**
   - Calculate a SHA-256 hash (`hash_file('sha256', $filePath)`) upon file upload and store `file_hash` in `import_jobs`. If a user uploads a file with a hash matching an active or recent `import_job` for that user/account, return the existing job ID or prompt the user to confirm duplicate processing.

4. **What metrics would you monitor for this import system?**
   - **Queue Health**: Job execution time, queue latency, and job failure rate.
   - **Import Volume & Success**: Ratio of `completed` vs. `failed` jobs per hour.
   - **Data Quality**: Global ratio of `failed_rows` to `total_rows` across all imports to catch parsing regressions.
   - **Worker Performance**: Peak memory utilization and CPU load during chunked streaming.

---

## 6. Test Instructions

Run all background import automated tests using:
```bash
php -d memory_limit=1G ./vendor/bin/phpunit tests/Feature/Api/ImportContactControllerTest.php tests/Unit/Jobs/ProcessContactImportJobTest.php
```

Or using `php artisan test`:
```bash
php -d memory_limit=512M artisan test --filter=ImportContactControllerTest
php -d memory_limit=512M artisan test --filter=ProcessContactImportJobTest
```

---

<p align="center">

![Monica’s Logo](https://user-images.githubusercontent.com/61099/242266547-63d98bd9-35f3-4dfe-92f4-a4a8dd75aa5c.png)

</p>
<h1 align="center">Document your life</h1>

<div align="center">

[![Docker pulls](https://img.shields.io/docker/pulls/library/monica)](https://hub.docker.com/_/monica/)
![Lines of code](https://sloc.xyz/github/monicahq/monica/)
[![Code coverage](https://img.shields.io/sonar/coverage/monica?server=https%3A%2F%2Fsonarcloud.io&style=flat-square&label=Coverage%20Status)](https://sonarcloud.io/project/activity?custom_metrics=coverage&graph=custom&id=monica)
[![License](https://img.shields.io/github/license/monicahq/monica)](https://github.com/monicahq/monica/blob/main/LICENSE.md)

</div>

## Monica is an open source personal relationship management system, that lets you document your life.
