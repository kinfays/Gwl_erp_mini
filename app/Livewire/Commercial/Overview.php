<?php

namespace App\Livewire\Commercial;

use App\Livewire\Commercial\Concerns\PicksMonthAndSegment;
use App\Livewire\Commercial\Concerns\ScopesCommercialByActor;
use App\Livewire\Concerns\EnforcesModuleAccess;
use App\Services\Commercial\CommercialKpiService;
use App\Services\Commercial\InsightService;
use Livewire\Component;

/**
 * Commercial > Overview, the home of the module (docs/23-module-commercial.md): for the viewer's reach, the three big cards
 * (Sales, Billing, Collection: actual, monthly target, efficiency ring, arrow against last month), "Districts at a glance" and
 * "Things to look at". Every figure is CommercialKpiService's; the list is InsightService's.
 */
class Overview extends Component
{
    use EnforcesModuleAccess;
    use PicksMonthAndSegment;
    use ScopesCommercialByActor;

    public function mount(): void
    {
        $this->enforceCommercial();
        $this->guard('commercial.view');
    }

    public function render(CommercialKpiService $kpi, InsightService $insights)
    {
        $context = $this->monthContext();
        $overview = $context['month'] ? $kpi->overview($this->actor(), $context['month'], $this->segment, $this->regionId) : null;

        return view('livewire.commercial.overview', [
            ...$this->commonView(),
            'context' => $context,
            'months' => $context['months'],
            'overview' => $overview,
            'insights' => $overview ? $insights->thingsToLookAt($this->actor(), $overview) : [],
            'kpi' => $kpi,
            'mayUpload' => $this->scope()->mayUpload($this->actor()),
            'canExport' => $this->scope()->mayExport($this->actor()),
        ]);
    }
}
