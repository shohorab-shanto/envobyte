<?php

namespace Tests\Feature\Api;

use App\Jobs\ProcessContactImportJob;
use App\Models\ImportJob;
use App\Models\User;
use App\Models\Vault;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ImportContactControllerTest extends TestCase
{
    use DatabaseTransactions;

    public function test_it_validates_file_upload()
    {
        $user = $this->createUser();
        $this->actingAs($user, 'sanctum');

        $response = $this->json('POST', '/api/import', []);

        $response->assertStatus(422);
        $response->assertJsonStructure([
            'error' => [
                'message',
                'error_code',
            ],
        ]);
    }

    public function test_it_creates_import_record_dispatches_job_and_returns_201()
    {
        Queue::fake();
        Storage::fake('local');

        $user = $this->createUser();
        $vault = $this->createVaultUser($user, Vault::PERMISSION_MANAGE);

        $csvContent = "first_name,last_name,email\nJohn,Doe,john@example.com\nJane,Smith,jane@example.com\n";
        $file = UploadedFile::fake()->createWithContent('contacts.csv', $csvContent);

        $response = $this->json('POST', '/api/import', [
            'file' => $file,
            'vault_id' => $vault->id,
        ]);

        $response->assertStatus(201);
        $response->assertJson([
            'data' => [
                'filename' => 'contacts.csv',
                'total_rows' => 0,
                'processed_rows' => 0,
                'failed_rows' => 0,
                'status' => 'pending',
            ],
        ]);

        $importJobId = $response->json('data.id');
        $this->assertNotNull($importJobId);

        $this->assertDatabaseHas('import_jobs', [
            'id' => $importJobId,
            'account_id' => $user->account_id,
            'user_id' => $user->id,
            'vault_id' => $vault->id,
            'filename' => 'contacts.csv',
            'status' => 'pending',
        ]);

        Queue::assertPushed(ProcessContactImportJob::class, function ($job) use ($importJobId) {
            return $job->importJobId === $importJobId;
        });

        // Ensure contacts were not created in the HTTP request
        $this->assertDatabaseMissing('contacts', [
            'first_name' => 'John',
            'last_name' => 'Doe',
        ]);
    }

    public function test_it_returns_import_status_and_progress()
    {
        $user = $this->createUser();
        $vault = $this->createVaultUser($user, Vault::PERMISSION_MANAGE);

        $importJob = ImportJob::create([
            'account_id' => $user->account_id,
            'user_id' => $user->id,
            'vault_id' => $vault->id,
            'filename' => 'contacts.csv',
            'file_path' => 'imports/contacts.csv',
            'total_rows' => 100,
            'processed_rows' => 50,
            'failed_rows' => 2,
            'status' => ImportJob::STATUS_PROCESSING,
            'started_at' => now(),
        ]);

        $response = $this->json('GET', "/api/import/{$importJob->id}");

        $response->assertStatus(200);
        $response->assertJson([
            'data' => [
                'id' => $importJob->id,
                'filename' => 'contacts.csv',
                'total_rows' => 100,
                'processed_rows' => 50,
                'failed_rows' => 2,
                'status' => 'processing',
                'progress_pct' => 50,
            ],
        ]);
    }

    public function test_it_enforces_auth_and_account_ownership()
    {
        $user1 = $this->createUser();
        $user2 = $this->createUser();

        $vault1 = $this->createVaultUser($user1, Vault::PERMISSION_MANAGE);

        $importJob = ImportJob::create([
            'account_id' => $user1->account_id,
            'user_id' => $user1->id,
            'vault_id' => $vault1->id,
            'filename' => 'contacts.csv',
            'file_path' => 'imports/contacts.csv',
            'total_rows' => 10,
            'processed_rows' => 0,
            'failed_rows' => 0,
            'status' => ImportJob::STATUS_PENDING,
        ]);

        // User2 belongs to another account and shouldn't access User1's import
        $this->actingAs($user2, 'sanctum');
        $response = $this->json('GET', "/api/import/{$importJob->id}");

        $response->assertStatus(404);
    }
}
