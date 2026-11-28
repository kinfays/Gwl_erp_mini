<?php

namespace App\Http\Controllers\Commercial;

use App\Http\Controllers\Concerns\EnforcesModuleAccess;
use App\Http\Controllers\Controller;
use App\Models\Permission;
use App\Services\Commercial\BillingUploadService;
use App\Services\Commercial\CommercialScope;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Receives the billing file as a plain multipart POST (not a Livewire temporary upload, whose 12 MB default is smaller than a
 * real month: the July 2026 Accra West file is 13.8 MB). Thin: BillingUploadService::stage() checks the permission, the
 * regional-office reach, the type and the size, stores the file and queues the reading; the Uploads screen then shows the
 * progress.
 */
class CommercialUploadController extends Controller
{
    use EnforcesModuleAccess;

    public function store(Request $request, BillingUploadService $uploads, CommercialScope $scope): RedirectResponse
    {
        abort_unless(config('gwl.commercial_module_enabled'), 404);
        $this->enforceModule($request, Permission::MODULE_COMMERCIAL);
        abort_unless($scope->mayUpload($request->user()), 403, 'The monthly billing report is uploaded by the regional office.');

        $request->validate(
            ['file' => ['required', 'file', 'max:'.(max(1, (int) config('gwl.commercial_upload_max_mb', 40)) * 1024)]],
            ['file.required' => 'Choose the Detailed Billing Report (.xlsx) to upload.', 'file.max' => 'The file is larger than '.config('gwl.commercial_upload_max_mb').' MB.']
        );

        try {
            $upload = $uploads->stage($request->user(), $request->file('file'), $request->input('region'));
        } catch (ValidationException $e) {
            return redirect()->route('commercial.uploads')->withErrors($e->errors())->withInput();
        }

        return redirect()->route('commercial.uploads', ['upload' => $upload->id])
            ->with('success', 'File received. It is being read and checked; this page shows the progress.');
    }
}
