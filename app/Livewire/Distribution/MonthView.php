<?php

namespace App\Livewire\Distribution;

use App\Livewire\Concerns\EnforcesModuleAccess;
use App\Livewire\Distribution\Concerns\ScopesDistributionByActor;
use App\Services\Distribution\SivService;
use Illuminate\Support\Carbon;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Distribution > Month view (docs/22-module-distribution.md): one month, every SIV district the user reaches (the officer's
 * region; one row for a district manager), with District | Initial | Final | Volume Supplied | Status and the region total.
 * Each district whose turn it is gets inline entry (Initial filled in and read-only, Final typed, Supplied shown live); one
 * that cannot take the month says why. Every rule and calculation is SivService's, every reach DistributionScope's: the browser
 * sends only a district id and what was typed, and the service re-resolves the district inside the actor's reach.
 */
class MonthView extends Component
{
    use EnforcesModuleAccess;
    use ScopesDistributionByActor;

    #[Url(except: null)]
    public $year = null;

    #[Url(except: null)]
    public $month = null;

    #[Url(as: 'region', except: null)]
    public $regionId = null;

    /** What is typed per district: [district id => ['initial' => '', 'final' => '']]. Initial counts only for a first reading. */
    public array $entries = [];

    public function mount(): void
    {
        $this->enforceDistribution();
        $this->guard('distribution.view');

        if (! $this->picksRegion()) {
            $this->regionId = null;
        } elseif (! $this->regionId || ! $this->scope()->regions($this->actor())->whereKey($this->regionId)->exists()) {
            $this->regionId = $this->defaultRegionId();
        }

        // The last full month by default: what an officer usually has to enter at the start of a month.
        $default = today()->startOfMonth()->subMonthNoOverflow();
        $this->year = $this->validYear($this->year) ?? $default->year;
        $this->month = $this->month !== null && (int) $this->month >= 1 && (int) $this->month <= 12 ? (int) $this->month : $default->month;
    }

    public function updatedRegionId(): void
    {
        $this->entries = [];
        $this->resetErrorBag();
    }

    public function updatedYear(): void
    {
        $this->year = $this->validYear($this->year) ?? today()->year;
        $this->entries = [];
        $this->resetErrorBag();
    }

    public function updatedMonth(): void
    {
        $this->month = max(1, min(12, (int) $this->month));
        $this->entries = [];
        $this->resetErrorBag();
    }

    public function save(int $districtId, SivService $siv): void
    {
        $this->guard('distribution.record_siv');

        $typed = $this->entries[$districtId] ?? [];
        $reading = $this->run(fn () => $siv->record($this->actor(), $districtId, [
            'period_month' => $this->period()->format('Y-m'),
            'initial_volume' => $typed['initial'] ?? null,
            'final_volume' => $typed['final'] ?? null,
        ]), "entries.{$districtId}");

        unset($this->entries[$districtId]);
        $this->resetErrorBag("entries.{$districtId}.*");
        $this->dispatch('toast', type: 'success', message: $reading->district->district_name.': '.$reading->period_month->format('F Y').' saved.');
    }

    public function render(SivService $siv)
    {
        $districts = $this->visibleDistricts()->with('region')->orderBy('district_name')->get();
        $table = $siv->monthTable($districts, $this->period());

        $previews = [];
        foreach ($table['rows'] as $row) {
            if (in_array($row['state'], [SivService::OPEN, SivService::OPEN_FIRST], true)) {
                $typed = $this->entries[$row['district']->id] ?? [];
                $previews[$row['district']->id] = $siv->preview(
                    $row['state'] === SivService::OPEN ? $row['prefill'] : ($typed['initial'] ?? null),
                    $typed['final'] ?? null
                );
            }
        }

        return view('livewire.distribution.month-view', [
            'table' => $table,
            'previews' => $previews,
            'years' => collect($siv->years())->push((int) $this->year)->unique()->sortDesc()->values()->all(),
            'monthNames' => collect(range(1, 12))->mapWithKeys(fn (int $m) => [$m => Carbon::create(2000, $m, 1)->format('F')]),
            'canExport' => $this->allows('distribution.export'),
            'regionName' => $this->picksRegion() ? $this->regionChoices()->firstWhere('id', (int) $this->regionId)?->region_name : $districts->first()?->region?->region_name,
        ] + $this->regionView());
    }

    protected function period(): Carbon
    {
        return Carbon::create((int) $this->year, (int) $this->month, 1)->startOfDay();
    }

    protected function validYear(mixed $year): ?int
    {
        return $year !== null && in_array((int) $year, app(SivService::class)->years(), true) ? (int) $year : null;
    }
}
