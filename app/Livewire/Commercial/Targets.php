<?php

namespace App\Livewire\Commercial;

use App\Livewire\Commercial\Concerns\ScopesCommercialByActor;
use App\Livewire\Concerns\EnforcesModuleAccess;
use App\Models\Region;
use App\Services\Commercial\CommercialKpiService;
use App\Services\Commercial\Money;
use App\Services\Commercial\TargetService;
use App\Services\Commercial\Volume;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Commercial > Monthly targets (docs/23-module-commercial.md section 5.8): a year picker and, per district of the region on
 * screen, ONE monthly value for each KPI (sales m3, billing and collection GH¢) and each group (Private, Government (MDAs)),
 * which is the target of every month of that year. Total (Private + Government) and the year (x12) are shown, never typed.
 *
 * Everyone with commercial.view reads the targets of their reach (a district user only their own district). Only the RCOM of
 * the region and super_admin edit: the inputs are rendered for them only, and TargetService refuses anyone else anyway. All
 * rules are TargetService's and CommercialKpiService's; who may do it is CommercialScope's.
 */
class Targets extends Component
{
    use EnforcesModuleAccess;
    use ScopesCommercialByActor;

    #[Url(except: null)]
    public $year = null;

    /** @var array<int|string, array<string, array{sales: string, billing: string, collection: string}>> typed values [district][segment][kpi] */
    public array $rows = [];

    /** Set when the inputs were filled from last year (nothing is saved until Save). */
    public ?int $copiedFrom = null;

    public function mount(): void
    {
        $this->enforceCommercial();
        $this->guard('commercial.view');

        $this->year = $this->validYear($this->year);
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

    /** Fills the inputs with last year's values; nothing is saved until Save targets. */
    public function copyLastYear(TargetService $targets): void
    {
        abort_unless($this->editable(), 403, 'Targets are set by the regional office.');
        $districts = $this->districts();
        $last = $targets->forYear($districts->pluck('id'), (int) $this->year - 1);

        if (! collect($last)->flatten()->contains(fn ($value) => $value !== null)) {
            $this->dispatch('toast', type: 'info', message: 'There are no targets for '.((int) $this->year - 1).' to copy.');

            return;
        }

        foreach ($districts as $district) {
            $this->rows[$district->id] = $this->inputs($last[$district->id]);
        }

        $this->copiedFrom = (int) $this->year - 1;
        $this->resetErrorBag();
        $this->dispatch('targets-changed');
    }

    public function save(TargetService $targets): void
    {
        $this->guard('commercial.manage_targets');
        abort_unless($this->regionOnScreen(), 404);

        $changed = $this->run(fn () => $targets->save($this->actor(), $this->regionOnScreen(), (int) $this->year, $this->rows), 'rows');

        $this->resetErrorBag();
        $this->copiedFrom = null;
        $this->load();
        $this->dispatch('targets-saved');
        $this->dispatch('toast', type: 'success', message: $changed > 0
            ? 'Monthly targets for '.$this->year.' saved ('.$changed.' '.($changed === 1 ? 'value' : 'values').' changed).'
            : 'Nothing changed.');
    }

    public function render(CommercialKpiService $kpi, TargetService $targets)
    {
        $districts = $this->districts();
        $ids = $districts->pluck('id');
        $saved = $targets->forYear($ids, (int) $this->year);
        $groups = TargetService::SEGMENTS;

        // Saved Total (Private + Government) and the region total of every column (CommercialKpiService's definitions).
        $totals = [];
        $region = [];

        foreach (array_keys(CommercialKpiService::KPIS) as $field) {
            foreach ($districts as $district) {
                $totals[$district->id][$field] = [
                    'monthly' => $kpi->segmentTarget($saved[$district->id], 'all', $field),
                    'missing' => $kpi->missingTargets($saved[$district->id], $field),
                ];
            }

            foreach (array_merge($groups, ['all']) as $segment) {
                $monthly = $kpi->regionTarget($field, $segment, $saved, $ids);
                $region[$field][$segment] = ['monthly' => $monthly, 'year' => $kpi->yearTarget($field, $monthly)];
            }
        }

        foreach ($totals as $id => $fields) {
            foreach ($fields as $field => $total) {
                $totals[$id][$field]['year'] = $kpi->yearTarget($field, $total['monthly']);
            }
        }

        return view('livewire.commercial.targets', [
            ...$this->commonView(),
            'districts' => $districts,
            'saved' => $saved,
            'totals' => $totals,
            'region' => $region,
            'editable' => $this->editable(),
            'years' => range((int) today()->year + 1, 2024),
            'regionShown' => $this->regionOnScreen(),
            'regionName' => $this->regionOnScreen() ? Region::query()->whereKey($this->regionOnScreen())->value('region_name') : null,
        ]);
    }

    protected function load(): void
    {
        $districts = $this->districts();
        $saved = app(TargetService::class)->forYear($districts->pluck('id'), (int) $this->year);
        $this->rows = [];
        $this->copiedFrom = null;

        foreach ($districts as $district) {
            $this->rows[$district->id] = $this->inputs($saved[$district->id]);
        }
    }

    /** Stored values -> input text with thousands separators ("57,104.48"); blank for no target. */
    protected function inputs(array $stored): array
    {
        $out = [];

        foreach (TargetService::SEGMENTS as $segment) {
            foreach (TargetService::KPIS as $kpi) {
                $value = $stored[$segment][$kpi] ?? null;
                $out[$segment][$kpi] = $value === null ? '' : ($kpi === 'sales' ? Volume::typedText($value) : Money::format((int) $value));
            }
        }

        return $out;
    }

    /** The region on screen: the reader's own, or the one picked (super_admin, Head Office reading every region). */
    protected function regionOnScreen(): ?int
    {
        return $this->scope()->regionFor($this->actor(), $this->regionId);
    }

    /** The RCOM of this region (own region, regional office) or super_admin. Everyone else reads only. */
    protected function editable(): bool
    {
        $regionId = $this->regionOnScreen();

        return $regionId !== null
            && $this->scope()->mayManageTargets($this->actor())
            && $this->scope()->writableRegions($this->actor())->whereKey($regionId)->exists();
    }

    /** The commercial districts of the region on screen that the viewer reaches (a district user: their own only). */
    protected function districts()
    {
        $regionId = $this->regionOnScreen();

        return $regionId
            ? $this->scope()->districtsIn($this->actor(), $regionId)->where('districts.region_id', $regionId)->orderBy('district_name')->get()
            : collect();
    }

    protected function validYear(mixed $year): int
    {
        return is_numeric($year) && (int) $year >= 2000 && (int) $year <= 2100 ? (int) $year : (int) today()->year;
    }
}
