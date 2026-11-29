<?php

namespace App\Livewire\Commercial;

use App\Livewire\Commercial\Concerns\PicksMonthAndSegment;
use App\Livewire\Commercial\Concerns\ScopesCommercialByActor;
use App\Livewire\Concerns\EnforcesModuleAccess;
use App\Services\Commercial\RankingService;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Commercial > Where you stand (docs/23-module-commercial.md): per KPI, the districts of the viewer's region ranked on the
 * efficiency of one group (Private by default, Government, or Total = Private + Government), a podium for the top three, the
 * viewer's district highlighted and a plain sentence ("You are 2nd of 5 on collection"). Fed ONLY by
 * RankingService::rankingPeers() (the one deliberate exception to district scoping).
 */
class Rankings extends Component
{
    use EnforcesModuleAccess;
    use PicksMonthAndSegment;
    use ScopesCommercialByActor;

    /** private | mda | all (Total). */
    #[Url(except: 'private')]
    public $group = 'private';

    public function mount(): void
    {
        $this->enforceCommercial();
        $this->guard('commercial.view');
    }

    public function render(RankingService $rankings)
    {
        $context = $this->monthContext();
        $this->group = RankingService::group($this->group);

        return view('livewire.commercial.rankings', [
            ...$this->commonView(),
            'context' => $context,
            'months' => $context['months'],
            'ranking' => $context['month'] ? $rankings->rankingPeers($this->actor(), $context['month'], $this->regionId, $this->group) : null,
            'groups' => RankingService::GROUPS,
            'rankingService' => $rankings,
        ]);
    }
}
