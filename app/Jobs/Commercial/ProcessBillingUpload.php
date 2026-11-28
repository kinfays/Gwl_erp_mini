<?php

namespace App\Jobs\Commercial;

use App\Models\ComUpload;
use App\Services\Commercial\BillingUploadService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Reads one staged Detailed Billing Report off the request (docs/23-module-commercial.md): a 67,000-customer file takes a
 * while. Every rule is BillingUploadService::analyze()'s; the Uploads screen polls the upload's progress. One try only: a
 * re-run would read the same file the same way, and the person can simply upload it again. Needs a queue worker.
 */
class ProcessBillingUpload implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 1800;

    public function __construct(public readonly int $uploadId) {}

    public function handle(BillingUploadService $uploads): void
    {
        $uploads->analyze($this->uploadId);
    }

    public function failed(?Throwable $exception): void
    {
        DB::table('com_uploads')
            ->where('id', $this->uploadId)
            ->whereIn('status', [ComUpload::QUEUED, ComUpload::PROCESSING])
            ->update([
                'status' => ComUpload::FAILED,
                'progress_note' => 'Reading the file stopped before the end. Upload it again; if it fails again, tell ICT.',
                'updated_at' => now(),
            ]);
    }
}
