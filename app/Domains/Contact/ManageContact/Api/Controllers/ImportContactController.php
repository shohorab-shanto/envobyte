<?php

namespace App\Domains\Contact\ManageContact\Api\Controllers;

use App\Http\Controllers\ApiController;
use App\Http\Resources\ImportJobResource;
use App\Jobs\ProcessContactImportJob;
use App\Models\ImportJob;
use App\Models\Vault;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class ImportContactController extends ApiController
{
    /**
     * Upload a CSV file and dispatch background import.
     */
    public function store(Request $request)
    {
        $user = $request->user();

        $request->validate([
            'file' => 'required|file|mimes:csv,txt|max:10240',
            'vault_id' => 'nullable|uuid|exists:vaults,id',
        ]);

        $vaultId = $request->input('vault_id');
        if ($vaultId) {
            $vault = $user->account->vaults()->where('vaults.id', $vaultId)->first();
            if (! $vault) {
                throw ValidationException::withMessages([
                    'vault_id' => ['The selected vault is invalid or not accessible.'],
                ]);
            }
        } else {
            $vault = $user->vaults()->first() ?? $user->account->vaults()->first();
            if (! $vault) {
                // Fallback: create default personal vault if none exists
                $vault = Vault::create([
                    'account_id' => $user->account_id,
                    'type' => Vault::TYPE_PERSONAL,
                    'name' => 'Default Vault',
                ]);
                $user->vaults()->attach($vault->id, ['permission' => Vault::PERMISSION_MANAGE]);
            }
        }

        $file = $request->file('file');
        $originalName = $file->getClientOriginalName();
        $storedPath = $file->store('imports', 'local');

        $importJob = ImportJob::create([
            'account_id' => $user->account_id,
            'user_id' => $user->id,
            'vault_id' => $vault->id,
            'filename' => $originalName,
            'file_path' => $storedPath,
            'total_rows' => 0,
            'processed_rows' => 0,
            'failed_rows' => 0,
            'status' => ImportJob::STATUS_PENDING,
        ]);

        ProcessContactImportJob::dispatch($importJob->id);

        return (new ImportJobResource($importJob))
            ->response()
            ->setStatusCode(201);
    }

    /**
     * Retrieve status and progress of an import job.
     */
    public function show(Request $request, $id)
    {
        $user = $request->user();

        $importJob = ImportJob::where('account_id', $user->account_id)
            ->findOrFail($id);

        return new ImportJobResource($importJob);
    }
}
