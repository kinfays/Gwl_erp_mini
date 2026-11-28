<?php

namespace App\Livewire\Commercial;

use App\Livewire\Commercial\Concerns\ScopesCommercialByActor;
use App\Livewire\Concerns\EnforcesModuleAccess;
use App\Services\Commercial\CommercialKpiService;
use App\Services\Commercial\Money;
use App\Services\Commercial\TargetService;
use App\Services\Commercial\Volume;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Commercial > Targets (docs/23-module-commercial.md): the RCOM picks a year and types the annual PRIVATE target of every
 * district of the region for sales (m3), billing and collection (GH¢). The region total is shown as the sum, and only when
 * every district has one (CommercialKpiService). All rules are TargetService's; who may do it is CommercialScope's.
 */
class Targets extends Component
{
    use EnforcesModuleAccess;
    use ScopesCommercialByActor;

    #[Url(except: null)]
    public $year = null;

    /** @var array<int|string, array{sales: string, billing: string, collection: string}> typed values by district id */
    public array $rows = [];

    public function mount(): void
    {
        $this->enforceCommercial();
        $this->guard('commercial.view', 'commercial.manage_targets');
        abort_unless($this->scope()->mayManageTargets($this->actor()), 403, 'Targets are set by the regional office.');

        $this->year = $this->validYear($this->year);
        $this->regionId = $this->picksRegion() ? $this->scope()->writableRegions($this->actor())->orderBy('region_name')->value('regions.id') : null;
        $this->load();
    }

    public function updatedYear(): void
    {
        $this->year = $this->validYear($this->year);
        $this->load();
    }

    public function updatedRegionId(): void
    {
        $this->load();
    }

    public function save(TargetService $targets): void
    {
        $this->guard('commercial.manage_targets');
        $regionId = $this->writeRegionId();

        $changed = $this->run(fn () => $targets->save($this->actor(), $regionId, (int) $this->year, $this->rows), 'rows');

        $this->resetErrorBag();
        $this->load();
        $this->dispatch('toast', type: 'success', message: $changed > 0
            ? 'Targets for '.$this->year.' saved ('.$changed.' '.($changed === 1 ? 'district' : 'districts').' changed).'
            : 'Nothing changed.');
    }

    public function render(CommercialKpiService $kpi, TargetService $targets)
    {
        $regionId = $this->writeRegionId();
        $districts = $this->districts($regionId);
        $saved = $targets->forYear($districts->pluck('id'), (int) $this->year);

        $totals = [];

        foreach (array_keys(CommercialKpiService::KPIS) as $field) {
            $totals[$field] = $kpi->regionTarget($field, $saved, $districts->pluck('id'));
        }

        return view('livewire.commercial.targets', [
            ...$this->commonView(),
            'districts' => $districts,
            'saved' => $saved,
            'totals' => $totals,
            'years' => range((int) today()->year + 1, 2024),
            'writableRegions' => $this->picksRegion() ? $this->scope()->writableRegions($this->actor())->orderBy('region_name')->get() : collect(),
        ]);
    }

    protected function load(): void
    {
        $districts = $this->districts($this->writeRegionId());
        $saved = app(TargetService::class)->forYear($districts->pluck('id'), (int) $this->year);
        $this->rows = [];

        foreach ($districts as $district) {
            $this->rows[$district->id] = [
                'sales' => Volume::input($saved[$district->id]['sales']),
                'billing' => Money::input($saved[$district->id]['billing']),
                'collection' => Money::input($saved[$district->id]['collection']),
            ];
        }
    }

    /** The region written to: super_admin's pick inside the regions they may write for, else the user's own. */
    protected function writeRegionId(): ?int
    {
        $writable = $this->scope()->writableRegions($this->actor());

        if ($this->picksRegion() && $this->regionId && (clone $writable)->whereKey((int) $this->regionId)->exists()) {
            return (int) $this->regionId;
        }

        return $writable->orderBy('region_name')->value('regions.id');
    }

    protected function districts(?int $regionId)
    {
        return $regionId
            ? $this->scope()->commercialDistricts()->where('districts.region_id', $regionId)->orderBy('district_name')->get()
            : collect();
    }

    protected function validYear(mixed $year): int
    {
        return is_numeric($year) && (int) $year >= 2000 && (int) $year <= 2100 ? (int) $year : (int) today()->year;
    }
}
