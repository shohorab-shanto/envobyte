<?php

namespace Tests\Unit\Jobs;

use App\Jobs\ProcessContactImportJob;
use App\Models\Contact;
use App\Models\ImportError;
use App\Models\ImportJob;
use App\Models\Vault;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ProcessContactImportJobTest extends TestCase
{
    use DatabaseTransactions;

    public function test_it_processes_valid_csv_rows_and_updates_progress()
    {
        Storage::fake('local');

        $user = $this->createUser();
        $vault = $this->createVaultUser($user, Vault::PERMISSION_MANAGE);

        $csvContent = "first_name,last_name,email\n"
            . "Alice,Smith,alice@example.com\n"
            . "Bob,Jones,bob@example.com\n"
            . "Charlie,Brown,charlie@example.com\n";

        $filePath = 'imports/test_valid.csv';
        Storage::disk('local')->put($filePath, $csvContent);

        $importJob = ImportJob::create([
            'account_id' => $user->account_id,
            'user_id' => $user->id,
            'vault_id' => $vault->id,
            'filename' => 'test_valid.csv',
            'file_path' => $filePath,
            'total_rows' => 3,
            'processed_rows' => 0,
            'failed_rows' => 0,
            'status' => ImportJob::STATUS_PENDING,
        ]);

        $job = new ProcessContactImportJob($importJob->id);
        $job->handle();

        $importJob->refresh();

        $this->assertEquals(ImportJob::STATUS_COMPLETED, $importJob->status);
        $this->assertEquals(3, $importJob->total_rows);
        $this->assertEquals(3, $importJob->processed_rows);
        $this->assertEquals(0, $importJob->failed_rows);
        $this->assertNotNull($importJob->completed_at);

        $this->assertDatabaseHas('contacts', [
            'vault_id' => $vault->id,
            'first_name' => 'Alice',
            'last_name' => 'Smith',
        ]);
        $this->assertDatabaseHas('contacts', [
            'vault_id' => $vault->id,
            'first_name' => 'Bob',
            'last_name' => 'Jones',
        ]);
    }

    public function test_it_handles_per_row_error_isolation()
    {
        Storage::fake('local');

        $user = $this->createUser();
        $vault = $this->createVaultUser($user, Vault::PERMISSION_MANAGE);

        $csvContent = "first_name,last_name,email\n"
            . "David,Miller,david@example.com\n"
            . ",,invalid-email\n" // invalid: no name & invalid email
            . "Emma,Watson,emma@example.com\n"
            . "Frank,Wright,bad-email-format\n"; // invalid email format

        $filePath = 'imports/test_mixed.csv';
        Storage::disk('local')->put($filePath, $csvContent);

        $importJob = ImportJob::create([
            'account_id' => $user->account_id,
            'user_id' => $user->id,
            'vault_id' => $vault->id,
            'filename' => 'test_mixed.csv',
            'file_path' => $filePath,
            'total_rows' => 4,
            'processed_rows' => 0,
            'failed_rows' => 0,
            'status' => ImportJob::STATUS_PENDING,
        ]);

        $job = new ProcessContactImportJob($importJob->id);
        $job->handle();

        $importJob->refresh();

        $this->assertEquals(ImportJob::STATUS_COMPLETED, $importJob->status);
        $this->assertEquals(4, $importJob->processed_rows);
        $this->assertEquals(2, $importJob->failed_rows);

        $this->assertDatabaseHas('import_errors', [
            'import_job_id' => $importJob->id,
            'row_number' => 2,
        ]);
        $this->assertDatabaseHas('import_errors', [
            'import_job_id' => $importJob->id,
            'row_number' => 4,
        ]);

        $this->assertDatabaseHas('contacts', [
            'vault_id' => $vault->id,
            'first_name' => 'David',
            'last_name' => 'Miller',
        ]);
        $this->assertDatabaseHas('contacts', [
            'vault_id' => $vault->id,
            'first_name' => 'Emma',
            'last_name' => 'Watson',
        ]);
    }

    public function test_it_marks_import_as_failed_if_no_contacts_imported()
    {
        Storage::fake('local');

        $user = $this->createUser();
        $vault = $this->createVaultUser($user, Vault::PERMISSION_MANAGE);

        $csvContent = "first_name,last_name,email\n"
            . ",,invalid-email\n"
            . ",,another-bad-email\n";

        $filePath = 'imports/test_invalid.csv';
        Storage::disk('local')->put($filePath, $csvContent);

        $importJob = ImportJob::create([
            'account_id' => $user->account_id,
            'user_id' => $user->id,
            'vault_id' => $vault->id,
            'filename' => 'test_invalid.csv',
            'file_path' => $filePath,
            'total_rows' => 2,
            'processed_rows' => 0,
            'failed_rows' => 0,
            'status' => ImportJob::STATUS_PENDING,
        ]);

        $job = new ProcessContactImportJob($importJob->id);
        $job->handle();

        $importJob->refresh();

        $this->assertEquals(ImportJob::STATUS_FAILED, $importJob->status);
        $this->assertEquals(2, $importJob->failed_rows);
        $this->assertStringContainsString('No contacts were successfully imported', $importJob->failure_message);
    }

    public function test_it_supports_retry_without_duplicating_committed_rows()
    {
        Storage::fake('local');

        $user = $this->createUser();
        $vault = $this->createVaultUser($user, Vault::PERMISSION_MANAGE);

        $csvContent = "first_name,last_name,email\n"
            . "Grace,Hopper,grace@example.com\n"
            . "Hank,Aaron,hank@example.com\n"
            . "Ivy,Queen,ivy@example.com\n";

        $filePath = 'imports/test_retry.csv';
        Storage::disk('local')->put($filePath, $csvContent);

        // Pre-create Grace Hopper contact to simulate row 1 being already committed
        Contact::create([
            'vault_id' => $vault->id,
            'first_name' => 'Grace',
            'last_name' => 'Hopper',
            'listed' => true,
        ]);

        $importJob = ImportJob::create([
            'account_id' => $user->account_id,
            'user_id' => $user->id,
            'vault_id' => $vault->id,
            'filename' => 'test_retry.csv',
            'file_path' => $filePath,
            'total_rows' => 3,
            'processed_rows' => 1, // Simulate row 1 was committed before job crash
            'failed_rows' => 0,
            'status' => ImportJob::STATUS_PROCESSING,
        ]);

        $job = new ProcessContactImportJob($importJob->id);
        $job->handle();

        $importJob->refresh();

        $this->assertEquals(ImportJob::STATUS_COMPLETED, $importJob->status);
        $this->assertEquals(3, $importJob->processed_rows);

        // Verify Grace Hopper was NOT duplicated
        $countGrace = Contact::where('vault_id', $vault->id)
            ->where('first_name', 'Grace')
            ->where('last_name', 'Hopper')
            ->count();
        $this->assertEquals(1, $countGrace);

        // Verify remaining contacts (Hank, Ivy) were created
        $this->assertDatabaseHas('contacts', [
            'vault_id' => $vault->id,
            'first_name' => 'Hank',
            'last_name' => 'Aaron',
        ]);
        $this->assertDatabaseHas('contacts', [
            'vault_id' => $vault->id,
            'first_name' => 'Ivy',
            'last_name' => 'Queen',
        ]);
    }
}
