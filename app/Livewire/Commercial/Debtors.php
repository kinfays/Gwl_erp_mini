<?php

namespace App\Livewire\Commercial;

use App\Livewire\Commercial\Concerns\PicksMonthAndSegment;
use App\Livewire\Commercial\Concerns\ScopesCommercialByActor;
use App\Livewire\Concerns\EnforcesModuleAccess;
use App\Services\Commercial\ArrearsAgeService;
use App\Services\Commercial\Vocabulary;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Commercial > Debtors and age of arrears (docs/23-module-commercial.md section 5.5): who owes, per district and route, with the
 * age of the arrears; top 20; totals by age band; customers who stopped paying; disconnected accounts that still owe; one
 * account's months. Needs commercial.view_customers; rows come only from ArrearsAgeService through CommercialScope::customers()
 * (a district user never reaches another district's customer: search finds nothing, an account link is a 404).
 */
class Debtors extends Component
{
    use EnforcesModuleAccess;
    use PicksMonthAndSegment;
    use ScopesCommercialByActor;
    use WithPagination;

    #[Url(except: null)]
    public $district = null;

    #[Url(except: 'all')]
    public string $list = 'all';

    #[Url(except: '')]
    public string $search = '';

    #[Url(except: 'balance_due')]
    public string $sort = 'balance_due';

    #[Url(except: 'desc')]
    public string $dir = 'desc';

    #[Url(except: null)]
    public $account = null;

    public function mount(): void
    {
        $this->enforceCommercial();
        $this->guard('commercial.view', 'commercial.view_customers');

        $this->district = $this->district ? $this->scope()->findDistrict($this->actor(), (int) $this->district)->id : null;
        $this->list = ArrearsAgeService::normaliseList($this->list);
    }

    public function updated(string $property): void
    {
        if (in_array($property, ['district', 'list', 'search', 'segment', 'month', 'regionId'], true)) {
            if ($property === 'list') {
                $this->list = ArrearsAgeService::normaliseList($this->list);
            }

            if ($property === 'district' && $this->district) {
                $this->district = $this->scope()->findDistrict($this->actor(), (int) $this->district)->id;
            }

            $this->resetPage();
        }
    }

    public function sortBy(string $column): void
    {
        abort_unless(in_array($column, ArrearsAgeService::SORTS, true), 404);
        $this->dir = $this->sort === $column && $this->dir === 'desc' ? 'asc' : 'desc';
        $this->sort = $column;
        $this->resetPage();
    }

    public function showAccount(string $accountNo): void
    {
        $this->account = $accountNo;
    }

    public function closeAccount(): void
    {
        $this->account = null;
    }

    public function render(ArrearsAgeService $arrears)
    {
        $context = $this->monthContext();
        $month = $context['month'];
        $districtId = $this->district ? (int) $this->district : null;

        $list = $month ? $arrears->debtors($this->actor(), $month, $this->segment, $districtId, $this->list, $this->search, $this->sort, $this->dir, $this->getPage(), 25, $this->regionId) : null;

        return view('livewire.commercial.debtors', [
            ...$this->commonView(),
            'context' => $context,
            'months' => $context['months'],
            'summary' => $month ? $arrears->districtSummary($this->actor(), $month, $this->segment, $districtId, $this->regionId) : null,
            // The MDAs view: owed and age of arrears by category (620, 621, 622, ...), and who has not paid in 90 days.
            'categorySummary' => $month && $this->segment === Vocabulary::MDA ? $arrears->categorySummary($this->actor(), $month, $this->segment, $districtId, $this->regionId) : null,
            'result' => $list,
            'detail' => $month && $this->account ? $arrears->account($this->actor(), (string) $this->account, $month, $this->regionId) : null,
            'districtChoices' => $this->scope()->districtsIn($this->actor(), $context['region_id'])->orderBy('district_name')->get(['districts.id', 'districts.district_name']),
            'districtNames' => $this->scope()->districts($this->actor())->pluck('district_name', 'districts.id'),
            'bands' => ArrearsAgeService::BANDS,
            'lists' => ArrearsAgeService::LISTS,
        ]);
    }
}
