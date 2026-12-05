<?php

namespace App\Livewire\Commercial;

use App\Livewire\Commercial\Concerns\PicksMonthAndSegment;
use App\Livewire\Commercial\Concerns\ScopesCommercialByActor;
use App\Livewire\Concerns\EnforcesModuleAccess;
use App\Services\Commercial\CustomerGrowthService;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Commercial > Customer growth (docs/23-module-commercial.md section 8): new, disconnected and reconnected customers per month
 * (from the account status, never from an account being absent), per district and per route, the customer base, the
 * disconnected accounts now and what they owe, what the new customers were billed and paid, a chart, the lists behind the
 * numbers (new customers; disconnected, reconnected, and the "not in this file" data check), searchable and exportable. Every
 * definition is CustomerGrowthService's; same reach as the customers.
 */
class CustomerGrowth extends Component
{
    use EnforcesModuleAccess;
    use PicksMonthAndSegment;
    use ScopesCommercialByActor;
    use WithPagination;

    public const ACCOUNTS_PAGE = 'accountsPage';

    #[Url(except: null)]
    public $district = null;

    #[Url(except: 'month')]
    public string $window = 'month';

    #[Url(except: '')]
    public string $search = '';

    #[Url(except: 'first_month')]
    public string $sort = 'first_month';

    #[Url(except: 'desc')]
    public string $dir = 'desc';

    /** The second list: disconnected | reconnected | missing (last month's accounts not in this file). */
    #[Url(except: 'disconnected')]
    public string $accounts = 'disconnected';

    #[Url(except: '')]
    public string $accountSearch = '';

    #[Url(except: 'owed')]
    public string $accountSort = 'owed';

    #[Url(except: 'desc')]
    public string $accountDir = 'desc';

    public function mount(): void
    {
        $this->enforceCommercial();
        $this->guard('commercial.view', 'commercial.view_customers');

        $this->district = $this->district ? $this->scope()->findDistrict($this->actor(), (int) $this->district)->id : null;
        $this->window = array_key_exists($this->window, CustomerGrowthService::WINDOWS) ? $this->window : 'month';
        $this->accounts = array_key_exists($this->accounts, CustomerGrowthService::ACCOUNT_LISTS) ? $this->accounts : 'disconnected';
    }

    public function updated(string $property): void
    {
        if ($property === 'district' && $this->district) {
            $this->district = $this->scope()->findDistrict($this->actor(), (int) $this->district)->id;
        }

        if ($property === 'accounts') {
            $this->accounts = array_key_exists($this->accounts, CustomerGrowthService::ACCOUNT_LISTS) ? $this->accounts : 'disconnected';
        }

        if (in_array($property, ['district', 'window', 'search', 'segment', 'month', 'regionId'], true)) {
            $this->resetPage();
        }

        if (in_array($property, ['district', 'accounts', 'accountSearch', 'segment', 'month', 'regionId'], true)) {
            $this->resetPage(self::ACCOUNTS_PAGE);
        }
    }

    public function sortBy(string $column): void
    {
        abort_unless(in_array($column, CustomerGrowthService::SORTS, true), 404);
        $this->dir = $this->sort === $column && $this->dir === 'desc' ? 'asc' : 'desc';
        $this->sort = $column;
        $this->resetPage();
    }

    public function sortAccountsBy(string $column): void
    {
        abort_unless(in_array($column, CustomerGrowthService::ACCOUNT_SORTS, true), 404);
        $this->accountDir = $this->accountSort === $column && $this->accountDir === 'desc' ? 'asc' : 'desc';
        $this->accountSort = $column;
        $this->resetPage(self::ACCOUNTS_PAGE);
    }

    public function render(CustomerGrowthService $growth)
    {
        $context = $this->monthContext();
        $month = $context['month'];
        $districtId = $this->district ? (int) $this->district : null;

        return view('livewire.commercial.customer-growth', [
            ...$this->commonView(),
            'context' => $context,
            'months' => $context['months'],
            'summary' => $month ? $growth->month($this->actor(), $month, $this->segment, $districtId, $this->regionId) : null,
            'series' => $month ? $growth->series($this->actor(), $this->segment, $districtId, $this->regionId) : [],
            'list' => $month ? $growth->newCustomers($this->actor(), $month, $this->segment, $districtId, $this->window, $this->search, $this->sort, $this->dir, $this->getPage(), 25, $this->regionId) : null,
            'accountList' => $month ? $growth->accounts($this->actor(), $month, $this->segment, $districtId, $this->accounts, $this->accountSearch, $this->accountSort, $this->accountDir, $this->getPage(self::ACCOUNTS_PAGE), 25, $this->regionId, self::ACCOUNTS_PAGE) : null,
            'districtChoices' => $this->scope()->districtsIn($this->actor(), $context['region_id'])->orderBy('district_name')->get(['districts.id', 'districts.district_name']),
            'districtNames' => $this->scope()->districts($this->actor())->pluck('district_name', 'districts.id'),
            'windows' => CustomerGrowthService::WINDOWS,
            'accountLists' => CustomerGrowthService::ACCOUNT_LISTS,
        ]);
    }
}
