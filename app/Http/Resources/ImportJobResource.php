<?php

namespace App\Http\Resources;

use App\Models\ImportJob;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin \App\Models\ImportJob
 */
class ImportJobResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @param  \Illuminate\Http\Request  $request
     */
    public function toArray($request): array
    {
        $res = [
            'id' => $this->id,
            'filename' => $this->filename,
            'total_rows' => (int) $this->total_rows,
            'processed_rows' => (int) $this->processed_rows,
            'failed_rows' => (int) $this->failed_rows,
            'status' => $this->status,
        ];

        if ($this->status === ImportJob::STATUS_PENDING && $this->started_at === null) {
            $res['created_at'] = $this->created_at?->toISOString();
        } else {
            $res['progress_pct'] = $this->progress_pct;
            $res['started_at'] = $this->started_at?->toISOString();
            $res['completed_at'] = $this->completed_at?->toISOString();
        }

        if ($this->failure_message) {
            $res['failure_message'] = $this->failure_message;
        }

        return $res;
    }
}
