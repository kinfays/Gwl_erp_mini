<?php

namespace App\Livewire\Commercial;

use App\Livewire\Commercial\Concerns\ScopesCommercialByActor;
use App\Livewire\Concerns\EnforcesModuleAccess;
use App\Models\ComUpload;
use App\Services\Commercial\BillingUploadService;
use App\Services\Commercial\Period;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Commercial > Uploads (docs/23-module-commercial.md): drop the month's Detailed Billing Report, follow the reading, see the
 * checks and the preview, then Publish (which replaces a live upload of the same month). History per month with who did
 * what. Regional office only (RCOM and regional-office Commercial Officers; super_admin picks the region). The file itself is
 * posted to CommercialUploadController; every rule is BillingUploadService's, every reach CommercialScope's.
 */
class Uploads extends Component
{
    use EnforcesModuleAccess;
    use ScopesCommercialByActor;

    #[Url(as: 'upload', except: null)]
    public $selected = null;

    public ?int $withdrawingId = null;

    public string $withdrawReason = '';

    public function mount(): void
    {
        $this->enforceCommercial();
        $this->guard('commercial.view', 'commercial.upload');
        abort_unless($this->scope()->mayUpload($this->actor()), 403, 'The monthly billing report is uploaded by the regional office.');

        if ($this->selected !== null) {
            // Another region's upload answers 404.
            $this->selected = $this->scope()->findUpload($this->actor(), (int) $this->selected)->id;
        }
    }

    public function show(int $uploadId): void
    {
        $this->selected = $this->scope()->findUpload($this->actor(), $uploadId)->id;
        $this->cancelWithdraw();
    }

    public function publish(int $uploadId, BillingUploadService $uploads): void
    {
        $this->guard('commercial.upload');
        $upload = $this->run(fn () => $uploads->publish($this->actor(), $uploadId), 'actions');

        $this->selected = $upload->id;
        $this->dispatch('toast', type: 'success', message: Period::label($upload->period_month).' is now live.');
    }

    public function discard(int $uploadId, BillingUploadService $uploads): void
    {
        $this->guard('commercial.upload');
        $this->run(fn () => $uploads->discard($this->actor(), $uploadId), 'actions');

        $this->dispatch('toast', type: 'success', message: 'The upload was discarded.');
    }

    public function startWithdraw(int $uploadId): void
    {
        $this->guard('commercial.upload');
        $this->withdrawingId = $this->scope()->findUpload($this->actor(), $uploadId)->id;
        $this->withdrawReason = '';
        $this->resetErrorBag();
    }

    public function cancelWithdraw(): void
    {
        $this->withdrawingId = null;
        $this->withdrawReason = '';
    }

    public function withdraw(BillingUploadService $uploads): void
    {
        $this->guard('commercial.upload');
        abort_unless($this->withdrawingId, 404);

        $upload = $this->run(fn () => $uploads->void($this->actor(), $this->withdrawingId, $this->withdrawReason), 'withdraw');

        $this->cancelWithdraw();
        $this->dispatch('toast', type: 'success', message: Period::label($upload->period_month).' was withdrawn.');
    }

    public function render()
    {
        $actor = $this->actor();
        $selected = $this->selected ? $this->scope()->uploads($actor)->with(['region', 'uploader', 'publisher'])->find((int) $this->selected) : null;

        $liveSameMonth = $selected?->period_month && $selected->isPending()
            ? ComUpload::query()->where('region_id', $selected->region_id)->live()->whereDate('live_period', $selected->period_month)->first()
            : null;

        return view('livewire.commercial.uploads', [
            ...$this->commonView(),
            'selectedUpload' => $selected,
            'liveSameMonth' => $liveSameMonth,
            'history' => $this->scope()->uploads($actor)->with(['region', 'uploader', 'publisher', 'voider'])->latest('id')->limit(40)->get(),
            'writableRegions' => $this->scope()->seesAll($actor) ? $this->scope()->writableRegions($actor)->orderBy('region_name')->get() : collect(),
            'maxMb' => (int) config('gwl.commercial_upload_max_mb', 40),
            'formErrors' => session('errors')?->getBag('default'),
            'flash' => session('success'),
        ]);
    }
}
