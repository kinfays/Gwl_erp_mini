<?php

namespace App\Livewire\Commercial;

use App\Livewire\Commercial\Concerns\PicksMonthAndSegment;
use App\Livewire\Commercial\Concerns\ScopesCommercialByActor;
use App\Livewire\Concerns\EnforcesModuleAccess;
use App\Models\District;
use App\Services\Commercial\CommercialKpiService;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Commercial > one district (docs/23-module-commercial.md): the three KPIs for the month and the year to date, month-by-month
 * charts (actual against target), and the routes table (search, sort, filter) with "Routes needing attention" on top. Routes
 * have no efficiency (there are no route targets). A route is always this district + its code. Figures: CommercialKpiService.
 */
class DistrictPage extends Component
{
    use EnforcesModuleAccess;
    use PicksMonthAndSegment;
    use ScopesCommercialByActor;

    public const SORTS = ['route_code', 'accounts', 'sales', 'billing', 'collection', 'collection_ratio', 'share', 'owed'];

    public int $districtId;

    #[Url(except: '')]
    public string $search = '';

    #[Url(except: 'billing')]
    public string $sort = 'billing';

    #[Url(except: 'desc')]
    public string $dir = 'desc';

    #[Url(except: 'all')]
    public string $show = 'all';

    public $switchTo = null;

    public function mount(int $districtId): void
    {
        $this->enforceCommercial();
        $this->guard('commercial.view');

        // Outside the user's reach (another region, a sibling district of a district user): 404.
        $district = $this->scope()->findDistrict($this->actor(), $districtId);
        $this->districtId = $district->id;
        $this->switchTo = $district->id;
        $this->regionId = $district->region_id;
    }

    public function updatedSwitchTo(): void
    {
        $district = $this->scope()->findDistrict($this->actor(), (int) $this->switchTo);

        $this->redirectRoute('commercial.district', ['district' => $district->id, 'month' => $this->month, 'segment' => $this->segment]);
    }

    public function sortBy(string $column): void
    {
        abort_unless(in_array($column, self::SORTS, true), 404);
        $this->dir = $this->sort === $column && $this->dir === 'desc' ? 'asc' : 'desc';
        $this->sort = $column;
    }

    public function render(CommercialKpiService $kpi)
    {
        $district = $this->district();
        $context = $this->monthContext();
        $payload = $context['month'] ? $kpi->district($this->actor(), $district, $context['month'], $this->segment) : null;

        return view('livewire.commercial.district-page', [
            ...$this->commonView(),
            'district' => $district,
            'context' => $context,
            'months' => $context['months'],
            'payload' => $payload,
            'row' => $payload['districts'][0] ?? null,
            'routes' => $payload ? $this->routes($payload) : [],
            'siblings' => $this->scope()->districts($this->actor())->where('districts.region_id', $district->region_id)->orderBy('district_name')->get(['districts.id', 'districts.district_name']),
            'kpi' => $kpi,
        ]);
    }

    protected function district(): District
    {
        return $this->scope()->findDistrict($this->actor(), $this->districtId);
    }

    /** The routes table after search, filter and sort (the figures themselves are the service's). */
    protected function routes(array $payload): array
    {
        $attention = collect($payload['attention'])->pluck('route_code')->unique()->all();
        $search = preg_replace('/\D/', '', $this->search);

        $rows = collect($payload['routes'])
            ->filter(fn ($route) => $search === '' || str_contains($route['route_code'], $search))
            ->filter(fn ($route) => $this->show !== 'attention' || in_array($route['route_code'], $attention, true))
            ->map(fn ($route) => $route + ['needs_attention' => in_array($route['route_code'], $attention, true)]);

        $sort = in_array($this->sort, self::SORTS, true) ? $this->sort : 'billing';
        $value = fn ($route) => match ($sort) {
            'route_code' => $route['route_code'],
            'collection_ratio' => $route['collection_ratio'] ?? -1,
            'share' => $route['share'] ?? -1,
            'owed' => $route['figures']['owed'],
            // Volumes are decimal strings: compared as zero-padded text, never as floats.
            'sales' => str_pad(\App\Services\Commercial\Volume::normalise($route['figures']['sales']), 20, '0', STR_PAD_LEFT),
            default => $route['figures'][$sort],
        };

        $rows = $this->dir === 'asc' ? $rows->sortBy($value) : $rows->sortByDesc($value);

        return $rows->values()->all();
    }
}
