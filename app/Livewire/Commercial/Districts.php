<?php

namespace App\Livewire\Commercial;

use App\Livewire\Commercial\Concerns\PicksMonthAndSegment;
use App\Livewire\Commercial\Concerns\ScopesCommercialByActor;
use App\Livewire\Concerns\EnforcesModuleAccess;
use App\Services\Commercial\CommercialKpiService;
use Livewire\Component;

/**
 * Commercial > Districts (docs/23-module-commercial.md): every district of the region (RCOM and regional-office officers) with
 * sales, billing, collection, their targets and efficiencies (Private only), the collection ratio and the region total. A
 * district-confined user is sent to their own district's page by the controller. Figures: CommercialKpiService.
 */
class Districts extends Component
{
    use EnforcesModuleAccess;
    use PicksMonthAndSegment;
    use ScopesCommercialByActor;

    public function mount(): void
    {
        $this->enforceCommercial();
        $this->guard('commercial.view');
    }

    public function render(CommercialKpiService $kpi)
    {
        $context = $this->monthContext();

        return view('livewire.commercial.districts', [
            ...$this->commonView(),
            'context' => $context,
            'months' => $context['months'],
            'overview' => $context['month'] ? $kpi->overview($this->actor(), $context['month'], $this->segment, $this->regionId) : null,
            'kpi' => $kpi,
        ]);
    }
}
