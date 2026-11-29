<?php

namespace App\Livewire\Commercial;

use App\Livewire\Commercial\Concerns\PicksMonthAndSegment;
use App\Livewire\Commercial\Concerns\ScopesCommercialByActor;
use App\Livewire\Concerns\EnforcesModuleAccess;
use App\Services\Commercial\CommercialKpiService;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Commercial > Districts (docs/23-module-commercial.md section 5.2): for each KPI (Sales m3, Billing, Collection) a table of
 * every district of the region (RCOM and regional-office officers) with Private | Government | Total columns and the region
 * total, showing the actual, the monthly target or the efficiency (the toggle above the tables), then the collection ratio
 * and the category breakdown. Total is always Private + Government (Others excluded). A district-confined user is sent to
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

    public function mount(): void
    {
        $this->enforceCommercial();
        $this->guard('commercial.view');
    }

    public function render(CommercialKpiService $kpi)
    {
        $context = $this->monthContext();
        $this->show = array_key_exists($this->show, self::VIEWS) ? $this->show : 'actual';

        return view('livewire.commercial.districts', [
            ...$this->commonView(),
            'context' => $context,
            'months' => $context['months'],
            'grid' => $context['month'] ? $kpi->groupGrid($this->actor(), $context['month'], $this->regionId) : null,
            'overview' => $context['month'] ? $kpi->overview($this->actor(), $context['month'], 'private', $this->regionId) : null,
            'breakdown' => $context['month'] ? $kpi->breakdown($this->actor(), $context['month'], $this->regionId) : null,
            'views' => self::VIEWS,
        ]);
    }
}
