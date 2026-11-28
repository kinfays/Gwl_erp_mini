<?php

namespace App\Livewire\Commercial;

use App\Livewire\Commercial\Concerns\PicksMonthAndSegment;
use App\Livewire\Commercial\Concerns\ScopesCommercialByActor;
use App\Livewire\Concerns\EnforcesModuleAccess;
use App\Services\Commercial\RankingService;
use Livewire\Component;

/**
 * Commercial > Where you stand (docs/23-module-commercial.md): per KPI, the districts of the viewer's region ranked on Private
 * efficiency, a podium for the top three, the viewer's district highlighted and a plain sentence ("You are 2nd of 5 on
 * collection"). Fed ONLY by RankingService::rankingPeers() (the one deliberate exception to district scoping); always Private.
 */
class Rankings extends Component
{
    use EnforcesModuleAccess;
    use PicksMonthAndSegment;
    use ScopesCommercialByActor;

    public function mount(): void
    {
        $this->enforceCommercial();
        $this->guard('commercial.view');
    }

    public function render(RankingService $rankings)
    {
        $context = $this->monthContext();

        return view('livewire.commercial.rankings', [
            ...$this->commonView(),
            'context' => $context,
            'months' => $context['months'],
            'ranking' => $context['month'] ? $rankings->rankingPeers($this->actor(), $context['month'], $this->regionId) : null,
            'rankingService' => $rankings,
        ]);
    }
}
