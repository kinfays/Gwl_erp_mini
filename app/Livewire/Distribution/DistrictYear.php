<?php

namespace App\Livewire\Distribution;

use App\Livewire\Concerns\EnforcesModuleAccess;
use App\Livewire\Distribution\Concerns\ScopesDistributionByActor;
use App\Models\District;
use App\Services\Distribution\SivService;
use App\Services\Distribution\Volume;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Distribution > District year view (docs/22-module-distribution.md): one district, one year, laid out like the officer's
 * Excel sheet (Month | Initial | Final | Volume Supplied) with the year total. The district's next month is the editable row;
 * its latest month has Edit and Void. A district manager sees only their own district, without any of those controls (the
 * service refuses them anyway). Every rule and calculation is SivService's, every reach DistributionScope's.
 */
class DistrictYear extends Component
{
    use EnforcesModuleAccess;
    use ScopesDistributionByActor;

    public int $districtId;

    #[Url(except: null)]
    public $year = null;

    /** The new month. period_month and initial_volume are only read for the district's first reading. */
    public array $form = ['period_month' => '', 'initial_volume' => '', 'final_volume' => ''];

    public ?int $editingId = null;

    public array $edit = ['initial_volume' => '', 'final_volume' => ''];

    public int $editVersion = 0;

    public bool $editInitial = false;

    public ?int $voidingId = null;

    public string $voidReason = '';

    public int $voidVersion = 0;

    /** The district switcher (bound to a select; changing it opens that district's page). */
    public $switchTo = null;

    public function mount(int $districtId): void
    {
        $this->enforceDistribution();
        $this->guard('distribution.view');

        // Outside the user's reach (another region, Head Office, a sibling district of a district manager): 404.
        $district = $this->scope()->findDistrict($this->actor(), $districtId);

        $this->districtId = $district->id;
        $this->switchTo = $district->id;
        $this->regionId = $this->picksRegion() ? $district->region_id : null;
        $this->year = $this->validYear($district, $this->year);
        $this->form['period_month'] = today()->format('Y-m');
    }

    public function updatedSwitchTo(): void
    {
        $district = $this->scope()->findDistrict($this->actor(), (int) $this->switchTo);

        $this->redirectRoute('distribution.district', ['district' => $district->id, 'year' => $this->year]);
    }

    public function updatedYear(): void
    {
        $this->year = $this->validYear($this->district(), $this->year);
        $this->cancelEdit();
        $this->cancelVoid();
    }

    // ------------------------------------------------------------------ new month

    public function record(SivService $siv): void
    {
        $this->guard('distribution.record_siv');
        $district = $this->district();
        $next = $siv->nextMonth($district);

        $reading = $this->run(fn () => $siv->record($this->actor(), $district->id, [
            // The month after the latest is the only one accepted; the typed month and Initial count only for a first reading.
            'period_month' => $next ? $next->format('Y-m') : $this->form['period_month'],
            'initial_volume' => $next ? null : $this->form['initial_volume'],
            'final_volume' => $this->form['final_volume'],
        ]));

        $this->form['initial_volume'] = '';
        $this->form['final_volume'] = '';
        $this->resetErrorBag();
        $this->year = $reading->period_month->year;
        $this->dispatch('toast', type: 'success', message: $reading->period_month->format('F Y').' saved.');
    }

    // ------------------------------------------------------------------ edit / void the latest month

    public function startEdit(int $readingId, SivService $siv): void
    {
        $this->guard('distribution.record_siv');
        $reading = $this->scope()->findReading($this->actor(), $readingId);
        abort_unless((int) $reading->district_id === $this->districtId, 404);

        $this->cancelVoid();
        $this->editingId = $reading->id;
        $this->editVersion = (int) $reading->lock_version;
        $this->editInitial = $siv->isFirst($reading);
        $this->edit = [
            'initial_volume' => Volume::format($reading->initial_volume, 3),
            'final_volume' => Volume::format($reading->final_volume, 3),
        ];
        $this->resetErrorBag();
    }

    public function cancelEdit(): void
    {
        $this->editingId = null;
        $this->edit = ['initial_volume' => '', 'final_volume' => ''];
        $this->editVersion = 0;
        $this->editInitial = false;
        $this->resetErrorBag('edit.*');
    }

    public function saveEdit(SivService $siv): void
    {
        $this->guard('distribution.record_siv');
        abort_unless($this->editingId, 422);

        $reading = $this->run(fn () => $siv->update($this->actor(), $this->editingId, $this->edit, $this->editVersion), 'edit');

        $this->cancelEdit();
        $this->dispatch('toast', type: 'success', message: $reading->period_month->format('F Y').' updated.');
    }

    public function startVoid(int $readingId): void
    {
        $this->guard('distribution.record_siv');
        $reading = $this->scope()->findReading($this->actor(), $readingId);
        abort_unless((int) $reading->district_id === $this->districtId, 404);

        $this->cancelEdit();
        $this->voidingId = $reading->id;
        $this->voidVersion = (int) $reading->lock_version;
        $this->voidReason = '';
        $this->resetErrorBag();
    }

    public function cancelVoid(): void
    {
        $this->voidingId = null;
        $this->voidReason = '';
        $this->voidVersion = 0;
        $this->resetErrorBag('void.*');
    }

    public function confirmVoid(SivService $siv): void
    {
        $this->guard('distribution.record_siv');
        abort_unless($this->voidingId, 422);

        $reading = $this->run(fn () => $siv->void($this->actor(), $this->voidingId, $this->voidReason, $this->voidVersion), 'void');

        $this->cancelVoid();
        $this->dispatch('toast', type: 'success', message: $reading->period_month->format('F Y').' voided. It can be entered again.');
    }

    // ------------------------------------------------------------------ view

    public function render(SivService $siv)
    {
        $district = $this->district();
        $table = $siv->yearTable($district, (int) $this->year);
        $prefill = $siv->prefillInitial($district);
        $hasReadings = $table['latest'] !== null;

        return view('livewire.distribution.district-year', [
            'district' => $district,
            'table' => $table,
            'years' => collect($siv->years($district))->push((int) $this->year)->unique()->sortDesc()->values()->all(),
            'hasReadings' => $hasReadings,
            'prefill' => $prefill,
            'nextMonth' => $table['next'],
            'nextIsFuture' => $table['next'] !== null && $siv->isFuture($table['next']),
            'canExport' => $this->allows('distribution.export'),
            // The switcher lists the user's districts (one for a district manager, so it is hidden).
            'districtChoices' => $this->scope()->districtsIn($this->actor(), $district->region_id)->orderBy('district_name')->get(),
            'newPreview' => $siv->preview($hasReadings ? $prefill : $this->form['initial_volume'], $this->form['final_volume']),
            'editPreview' => $this->editingId ? $siv->preview($this->edit['initial_volume'], $this->edit['final_volume']) : null,
        ] + $this->regionView());
    }

    /** Re-resolved inside the user's reach on every request: a tampered id is a 404, never another district's data. */
    protected function district(): District
    {
        return $this->scope()->districts($this->actor())->with('region')->whereKey($this->districtId)->firstOrFail();
    }

    protected function validYear(District $district, mixed $year): int
    {
        $siv = app(SivService::class);
        $years = $siv->years($district);

        if ($year !== null && in_array((int) $year, $years, true)) {
            return (int) $year;
        }

        $next = $siv->nextMonth($district);

        return $next && in_array($next->year, $years, true) ? $next->year : $years[0];
    }
}
