<?php

namespace App\Livewire\Commercial;

use App\Livewire\Commercial\Concerns\PicksMonthAndSegment;
use App\Livewire\Commercial\Concerns\ScopesCommercialByActor;
use App\Livewire\Concerns\EnforcesModuleAccess;
use App\Models\District;
use App\Services\Commercial\CommercialKpiService;
use App\Services\Commercial\DashboardService;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Commercial > Districts (docs/23-module-commercial.md section 5.2): for each KPI (Sales m3, Billing, Collection) a table of
 * every district of the region (RCOM and regional-office officers) with Private | Government | Total columns and the region
 * total, showing the actual, the monthly target or the efficiency (the toggle above the tables), then the collection ratio
 * and the category breakdown. Total is always Private + Government. A district-confined user is sent to
 * their own district's page by the controller. Every figure is CommercialKpiService::groupGrid()'s.
 */
class Districts extends Component
{
    use EnforcesModuleAccess;
    use PicksMonthAndSegment;
    use ScopesCommercialByActor;

    public const VIEWS = ['actual' => 'Actual', 'target' => 'Target', 'efficiency' => 'Efficiency'];

    #[Url(except: 'actual')]
    public $show = 'actual';

    /**
     * The category breakdown's District filter ("All districts" = null). Only for people who read a whole region (regional
     * office, Head Office reading regions, super_admin); always re-resolved inside CommercialScope and the region on screen,
     * so another region's district, a sibling of a district user or a non-number is a 404 before anything else.
     */
    #[Url(except: null)]
    public $district = null;

    public function mount(): void
    {
        $this->enforceCommercial();
        $this->guard('commercial.view');
        $this->district = $this->breakdownDistrict()?->id;
    }

    public function updatedDistrict(): void
    {
        $this->district = $this->breakdownDistrict()?->id;
    }

    public function updatedRegionId(): void
    {
        $this->district = null;
    }

    /** The picked district, resolved in the reach and the region on screen (404 otherwise); null for "All districts". */
    protected function breakdownDistrict(): ?District
    {
        if ($this->district === null || $this->district === '') {
            return null;
        }

        abort_unless(is_numeric($this->district) && app(DashboardService::class)->readsRegion($this->actor()), 404);

        return $this->scope()->districtsIn($this->actor(), $this->currentRegionId())
            ->where('districts.region_id', (int) $this->currentRegionId())
            ->whereKey((int) $this->district)
            ->firstOrFail();
    }

    public function render(CommercialKpiService $kpi)
    {
        $context = $this->monthContext();
        $this->show = array_key_exists($this->show, self::VIEWS) ? $this->show : 'actual';
        $breakdownDistrict = $this->breakdownDistrict();

        return view('livewire.commercial.districts', [
            ...$this->commonView(),
            'context' => $context,
            'months' => $context['months'],
            'grid' => $context['month'] ? $kpi->groupGrid($this->actor(), $context['month'], $this->regionId) : null,
            'overview' => $context['month'] ? $kpi->overview($this->actor(), $context['month'], 'private', $this->regionId) : null,
            'breakdown' => $context['month'] ? $kpi->breakdown($this->actor(), $context['month'], $this->regionId, $breakdownDistrict?->id) : null,
            'breakdownDistrict' => $breakdownDistrict,
            'breakdownChoices' => app(DashboardService::class)->readsRegion($this->actor()) && $context['region_id']
                ? $this->scope()->districtsIn($this->actor(), $context['region_id'])->where('districts.region_id', $context['region_id'])->orderBy('district_name')->get(['districts.id', 'districts.district_name'])
                : collect(),
            'views' => self::VIEWS,
        ]);
    }
}
