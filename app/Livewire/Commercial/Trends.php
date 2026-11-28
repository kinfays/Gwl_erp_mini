<?php

namespace App\Livewire\Commercial;

use App\Livewire\Commercial\Concerns\PicksMonthAndSegment;
use App\Livewire\Commercial\Concerns\ScopesCommercialByActor;
use App\Livewire\Concerns\EnforcesModuleAccess;
use App\Services\Commercial\TrendService;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Commercial > Trends and insights (docs/23-module-commercial.md section 5.7): month on month, year to date, same month last
 * year, 3-month average and direction; unbilled / estimated shares; meter health; owed and credits; category mix; collection
 * ratio over time. Needs at least 3 uploaded months. Every figure is TrendService's (ratios CommercialKpiService's).
 */
class Trends extends Component
{
    use EnforcesModuleAccess;
    use PicksMonthAndSegment;
    use ScopesCommercialByActor;

    #[Url(except: null)]
    public $district = null;

    public function mount(): void
    {
        $this->enforceCommercial();
        $this->guard('commercial.view');
        $this->district = $this->district ? $this->scope()->findDistrict($this->actor(), (int) $this->district)->id : null;
    }

    public function updatedDistrict(): void
    {
        $this->district = $this->district ? $this->scope()->findDistrict($this->actor(), (int) $this->district)->id : null;
    }

    public function render(TrendService $trends)
    {
        $context = $this->monthContext();

        return view('livewire.commercial.trends', [
            ...$this->commonView(),
            'context' => $context,
            'months' => $context['months'],
            'trends' => $context['month'] ? $trends->trends($this->actor(), $context['month'], $this->segment, $this->district ? (int) $this->district : null, $this->regionId) : null,
            'districtChoices' => $this->scope()->districtsIn($this->actor(), $context['region_id'])->orderBy('district_name')->get(['districts.id', 'districts.district_name']),
            'minMonths' => TrendService::MIN_MONTHS,
        ]);
    }
}
