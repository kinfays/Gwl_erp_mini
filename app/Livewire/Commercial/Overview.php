<?php

namespace App\Livewire\Commercial;

use App\Livewire\Commercial\Concerns\PicksMonthAndSegment;
use App\Livewire\Commercial\Concerns\ScopesCommercialByActor;
use App\Livewire\Concerns\EnforcesModuleAccess;
use App\Models\District;
use App\Services\Commercial\BreakdownService;
use App\Services\Commercial\CategoryGroups;
use App\Services\Commercial\CommercialKpiService;
use App\Services\Commercial\DashboardService;
use App\Services\Commercial\FactReader;
use App\Services\Commercial\InsightService;
use App\Services\Commercial\NrwService;
use App\Services\Commercial\Vocabulary;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Commercial > Overview, the home of the module (docs/23-module-commercial.md), with two tabs in the URL (`?tab=`):
 *  - Overview (default): for the viewer's reach, the three big cards (Sales, Billing, Collection: actual, monthly target,
 *    efficiency ring, arrow against last month), "Districts at a glance" and "Things to look at". Every figure is
 *    CommercialKpiService's; the list is InsightService's.
 *  - Dashboard: the same figures over a report period of uploaded months (From..To), composed ONLY by DashboardService.
 *  - Breakdown: one month by account status, bill status, consumption band and the top 10 routes, worked out ONLY by
 *    BreakdownService (customer rows: needs commercial.view_customers, 403 without it; the tab is not offered then).
 * Each tab runs only its own queries; the Overview's month and the Dashboard's period are separate.
 */
class Overview extends Component
{
    use EnforcesModuleAccess;
    use PicksMonthAndSegment;
    use ScopesCommercialByActor;

    public const TABS = ['overview' => 'Overview', 'dashboard' => 'Dashboard', 'breakdown' => 'Breakdown'];

    #[Url(except: 'overview')]
    public $tab = 'overview';

    /** The Dashboard's report period ('Y-m', uploaded months only; DashboardService::period() decides). */
    #[Url(except: null)]
    public $from = null;

    #[Url(except: null)]
    public $to = null;

    /** The Dashboard's and Breakdown's District select (people who read a whole region): a district id, re-resolved inside the reach. */
    #[Url(except: null)]
    public $district = null;

    public function mount(): void
    {
        $this->enforceCommercial();
        $this->guard('commercial.view');
        $this->tab = self::tab($this->tab);
    }

    /** A request value -> one of TABS (anything else is the Overview). */
    public static function tab(mixed $value): string
    {
        return is_string($value) && array_key_exists($value, self::TABS) ? $value : 'overview';
    }

    public function updatedRegionId(): void
    {
        // Another region: its own months and districts.
        $this->district = null;
        $this->from = null;
        $this->to = null;
    }

    public function updatedDistrict(): void
    {
        $this->district = $this->district === '' ? null : $this->district;
    }

    public function render(CommercialKpiService $kpi)
    {
        $this->tab = self::tab($this->tab);

        return match ($this->tab) {
            'dashboard' => $this->renderDashboard($kpi),
            'breakdown' => $this->renderBreakdown($kpi),
            default => $this->renderOverview($kpi),
        };
    }

    /**
     * The District select of a region reader, resolved inside the reach and the region on screen before anything else (out of
     * reach, a sibling, another region: 404). Null for "All districts".
     */
    protected function pickedDistrict(?int $regionId): ?District
    {
        if ($this->district === null || $this->district === '') {
            return null;
        }

        $district = $regionId
            ? $this->scope()->districtsIn($this->actor(), $regionId)->where('districts.region_id', $regionId)->whereKey((int) $this->district)->first()
            : null;
        abort_unless($district instanceof District && (string) $district->id === (string) $this->district, 404);

        return $district;
    }

    /** @return array<int, string> the District select's choices (id => name) for a region reader, else none. */
    protected function districtChoices(bool $readsRegion, ?int $regionId): array
    {
        return $readsRegion && $regionId
            ? $this->scope()->districtsIn($this->actor(), $regionId)->where('districts.region_id', $regionId)->orderBy('district_name')->pluck('districts.district_name', 'districts.id')->all()
            : [];
    }

    protected function renderBreakdown(CommercialKpiService $kpi)
    {
        $this->guard('commercial.view_customers');
        $actor = $this->actor();
        $context = $this->monthContext();
        $district = $this->pickedDistrict($context['region_id']);
        $readsRegion = app(DashboardService::class)->readsRegion($actor);

        return view('livewire.commercial.overview', [
            ...$this->commonView(),
            'tab' => 'breakdown',
            'context' => $context,
            'months' => $context['months'],
            'breakdown' => $context['month'] ? app(BreakdownService::class)->build($actor, $context['month'], $this->segment, $this->regionId, $district) : null,
            'readsRegion' => $readsRegion,
            'districtChoices' => $this->districtChoices($readsRegion, $context['region_id']),
            'mayUpload' => $this->scope()->mayUpload($actor),
            'canExport' => $this->scope()->mayExport($actor),
        ]);
    }

    protected function renderOverview(CommercialKpiService $kpi)
    {
        $insights = app(InsightService::class);
        $context = $this->monthContext();
        $overview = $context['month'] ? $kpi->overview($this->actor(), $context['month'], $this->segment, $this->regionId) : null;
        // The MDAs line of "Things to look at" (they owe a lot and pay little), whatever group is on screen.
        $mda = $context['month'] ? $kpi->overview($this->actor(), $context['month'], Vocabulary::MDA, $this->regionId) : null;
        $uploadId = $context['month'] && $context['region_id'] ? (app(FactReader::class)->liveMonths($context['region_id'])[$context['month']] ?? null) : null;

        return view('livewire.commercial.overview', [
            ...$this->commonView(),
            'tab' => 'overview',
            'context' => $context,
            'months' => $context['months'],
            'overview' => $overview,
            'insights' => $overview ? $insights->thingsToLookAt($this->actor(), $overview, $mda, app(NrwService::class)->insights($this->actor(), $context['month'], $this->regionId)) : [],
            // Only the people who may edit the mapping are told about categories that are not in it.
            'unmapped' => $uploadId && CategoryGroups::mayEdit($this->actor()) ? CategoryGroups::unmappedIn([$uploadId]) : [],
            'kpi' => $kpi,
            'mayUpload' => $this->scope()->mayUpload($this->actor()),
            'canExport' => $this->scope()->mayExport($this->actor()),
        ]);
    }

    protected function renderDashboard(CommercialKpiService $kpi)
    {
        $dashboard = app(DashboardService::class);
        $actor = $this->actor();
        $this->segment = Vocabulary::segment($this->segment);
        $context = $kpi->context($actor, $this->regionId);
        $readsRegion = $dashboard->readsRegion($actor);

        // The District select, resolved inside the reach before anything else (out of reach, a sibling, another region: 404).
        $district = $this->pickedDistrict($context['region_id']);

        $period = $dashboard->period($context['months'], $this->from, $this->to);
        $this->from = $period['from'];
        $this->to = $period['to'];
        $payload = $dashboard->build($actor, $period, $this->segment, $this->regionId, $district);

        return view('livewire.commercial.overview', [
            ...$this->commonView(),
            'tab' => 'dashboard',
            'context' => $context,
            'months' => $context['months'],
            'period' => $period,
            'dashboard' => $payload,
            'readsRegion' => $readsRegion,
            'districtChoices' => $this->districtChoices($readsRegion, $context['region_id']),
            'mayUpload' => $this->scope()->mayUpload($actor),
            'canExport' => $this->scope()->mayExport($actor),
        ]);
    }
}
