<?php

namespace App\Jobs;

use App\Domains\Contact\ManageContact\Services\CreateContact;
use App\Models\ImportError;
use App\Models\ImportJob;
use Carbon\Carbon;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

class ProcessContactImportJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $importJobId;

    /**
     * Create a new job instance.
     */
    public function __construct(int $importJobId)
    {
        $this->importJobId = $importJobId;
    }

    /**
     * Execute the job.
     */
    public function handle(): void
    {
        $importJob = ImportJob::find($this->importJobId);

        if (! $importJob || $importJob->status === ImportJob::STATUS_COMPLETED) {
            return;
        }

        // Update status to processing
        $importJob->update([
            'status' => ImportJob::STATUS_PROCESSING,
            'started_at' => $importJob->started_at ?? Carbon::now(),
        ]);

        $filePath = $importJob->file_path;
        $fullPath = Storage::disk('local')->exists($filePath)
            ? Storage::disk('local')->path($filePath)
            : $filePath;

        if (! file_exists($fullPath) || ! is_readable($fullPath)) {
            $importJob->update([
                'status' => ImportJob::STATUS_FAILED,
                'failure_message' => "Stored file not found or unreadable at path: {$filePath}",
                'completed_at' => Carbon::now(),
            ]);
            return;
        }

        $handle = fopen($fullPath, 'r');
        if ($handle === false) {
            $importJob->update([
                'status' => ImportJob::STATUS_FAILED,
                'failure_message' => "Failed to open CSV stream for file: {$filePath}",
                'completed_at' => Carbon::now(),
            ]);
            return;
        }

        try {
            // Read header row
            $rawHeader = fgetcsv($handle);
            if (! $rawHeader) {
                $importJob->update([
                    'status' => ImportJob::STATUS_FAILED,
                    'failure_message' => 'CSV file is empty or missing headers.',
                    'completed_at' => Carbon::now(),
                ]);
                fclose($handle);
                return;
            }

            $headers = array_map(function ($col) {
                $trimmed = trim(mb_strtolower($col));
                $snake = Str::snake($trimmed);
                // Map common column aliases
                return match ($snake) {
                    'firstname', 'given_name' => 'first_name',
                    'lastname', 'family_name', 'surname' => 'last_name',
                    'middlename' => 'middle_name',
                    'maidenname' => 'maiden_name',
                    'nick_name' => 'nickname',
                    default => $snake,
                };
            }, $rawHeader);

            // Calculate total data rows if not already calculated
            if ($importJob->total_rows <= 0) {
                $totalRows = 0;
                while (($line = fgetcsv($handle)) !== false) {
                    // ignore blank rows
                    if (array_filter($line)) {
                        $totalRows++;
                    }
                }
                $importJob->update(['total_rows' => $totalRows]);
                rewind($handle);
                fgetcsv($handle); // skip header row again
            }

            $chunkSize = 50;
            $rowNumber = 0;
            $skippedRows = $importJob->processed_rows;

            $chunkBuffer = [];

            while (($row = fgetcsv($handle)) !== false) {
                // Ignore completely empty lines
                if (! array_filter($row)) {
                    continue;
                }

                $rowNumber++;

                // Retry safety: skip rows that were committed in previous attempts
                if ($rowNumber <= $skippedRows) {
                    continue;
                }

                // Combine row values with headers
                $rowData = [];
                foreach ($headers as $index => $headerKey) {
                    $rowData[$headerKey] = isset($row[$index]) ? trim($row[$index]) : null;
                }

                $chunkBuffer[] = [
                    'row_number' => $rowNumber,
                    'data' => $rowData,
                ];

                if (count($chunkBuffer) >= $chunkSize) {
                    $this->processChunk($importJob, $chunkBuffer);
                    $chunkBuffer = [];
                }
            }

            // Process any remaining rows in the final buffer
            if (count($chunkBuffer) > 0) {
                $this->processChunk($importJob, $chunkBuffer);
            }

            fclose($handle);

            // Refresh model instance for final state evaluation
            $importJob->refresh();

            $successfulRows = $importJob->processed_rows - $importJob->failed_rows;

            if ($importJob->total_rows > 0 && $successfulRows <= 0) {
                $importJob->update([
                    'status' => ImportJob::STATUS_FAILED,
                    'failure_message' => 'No contacts were successfully imported.',
                    'completed_at' => Carbon::now(),
                ]);
            } else {
                $importJob->update([
                    'status' => ImportJob::STATUS_COMPLETED,
                    'completed_at' => Carbon::now(),
                ]);
            }
        } catch (Throwable $e) {
            if (is_resource($handle)) {
                fclose($handle);
            }

            $importJob->update([
                'status' => ImportJob::STATUS_FAILED,
                'failure_message' => 'System error during background import: ' . $e->getMessage(),
                'completed_at' => Carbon::now(),
            ]);
        }
    }

    /**
     * Process a chunk of rows atomically in a database transaction.
     */
    private function processChunk(ImportJob $importJob, array $chunk): void
    {
        DB::transaction(function () use ($importJob, $chunk) {
            $newProcessedCount = 0;
            $newFailedCount = 0;

            foreach ($chunk as $item) {
                $rowNumber = $item['row_number'];
                $data = $item['data'];

                $errors = $this->validateRow($data);

                if (! empty($errors)) {
                    ImportError::create([
                        'import_job_id' => $importJob->id,
                        'row_number' => $rowNumber,
                        'errors' => $errors,
                        'row_data' => $data,
                    ]);
                    $newFailedCount++;
                    $newProcessedCount++;
                    continue;
                }

                try {
                    $contactData = [
                        'account_id' => $importJob->account_id,
                        'vault_id' => $importJob->vault_id,
                        'author_id' => $importJob->user_id,
                        'first_name' => $data['first_name'] ?? null,
                        'last_name' => $data['last_name'] ?? null,
                        'middle_name' => $data['middle_name'] ?? null,
                        'nickname' => $data['nickname'] ?? null,
                        'maiden_name' => $data['maiden_name'] ?? null,
                        'prefix' => $data['prefix'] ?? null,
                        'suffix' => $data['suffix'] ?? null,
                        'listed' => true,
                    ];

                    app(CreateContact::class)->execute($contactData);
                    $newProcessedCount++;
                } catch (Throwable $e) {
                    ImportError::create([
                        'import_job_id' => $importJob->id,
                        'row_number' => $rowNumber,
                        'errors' => ['contact_creation' => [$e->getMessage()]],
                        'row_data' => $data,
                    ]);
                    $newFailedCount++;
                    $newProcessedCount++;
                }
            }

            $importJob->increment('processed_rows', $newProcessedCount);
            $importJob->increment('failed_rows', $newFailedCount);
        });
    }

    /**
     * Validate an individual row's data.
     */
    private function validateRow(array $data): array
    {
        $errors = [];

        $firstName = $data['first_name'] ?? null;
        $lastName = $data['last_name'] ?? null;
        $nickname = $data['nickname'] ?? null;
        $name = $data['name'] ?? null;

        // Row must have at least one name identifier
        if (empty($firstName) && empty($lastName) && empty($nickname) && empty($name)) {
            $errors['name'] = ['At least first name, last name, or nickname is required.'];
        }

        // Validate email format if provided
        if (! empty($data['email'])) {
            if (! filter_var($data['email'], FILTER_VALIDATE_EMAIL)) {
                $errors['email'] = ['Invalid email format.'];
            }
        }

        return $errors;
    }

    /**
     * Handle job failure callback.
     */
    public function failed(Throwable $exception): void
    {
        $importJob = ImportJob::find($this->importJobId);
        if ($importJob && $importJob->status !== ImportJob::STATUS_COMPLETED) {
            $importJob->update([
                'status' => ImportJob::STATUS_FAILED,
                'failure_message' => 'Job failed unexpectedly: ' . $exception->getMessage(),
                'completed_at' => Carbon::now(),
            ]);
        }
    }
}
