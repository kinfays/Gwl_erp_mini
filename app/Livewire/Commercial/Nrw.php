<?php

namespace App\Livewire\Commercial;

use App\Livewire\Commercial\Concerns\ScopesCommercialByActor;
use App\Livewire\Concerns\EnforcesModuleAccess;
use App\Services\Commercial\NrwService;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Commercial > Non-revenue water (docs/23-module-commercial.md section 13), INDICATIVE: for the region on screen and one month,
 * the district table (supplied, billed, NRW m3 and %, billed per 100 supplied, the estimated share, the value of water lost
 * with commercial.view, a status), the region total of the OK districts, the 12-month trend of the region or a district and the
 * NRW ranking. Every figure is NrwService's; the reach is CommercialScope's (a district picked for the trend is re-resolved
 * inside it, 404 outside). Needs commercial.view_nrw and the Distribution module.
 */
class Nrw extends Component
{
    use EnforcesModuleAccess;
    use ScopesCommercialByActor;

    #[Url(except: null)]
    public $month = null;

    #[Url(as: 'region', except: null)]
    public $regionId = null;

    /** The trend shown: null = the region (OK districts), else a district id inside the reach. */
    #[Url(except: null)]
    public $district = null;

    #[Url(except: false)]
    public $rolling = false;

    public function mount(): void
    {
        $this->enforceCommercial();
        $this->guard('commercial.view_nrw');
        $this->district = $this->resolveDistrict($this->district);
    }

    public function updatedDistrict(): void
    {
        $this->district = $this->resolveDistrict($this->district);
    }

    public function updatedRegionId(): void
    {
        $this->district = null;
    }

    public function render(NrwService $nrw)
    {
        $enabled = NrwService::enabled();
        $report = $enabled ? $nrw->report($this->actor(), NrwService::REACH_COMMERCIAL, $this->regionId, is_string($this->month) ? $this->month : null) : null;
        $this->month = $report['month'] ?? null;

        return view('livewire.commercial.nrw', [
            ...$this->commonView(),
            'enabled' => $enabled,
            'report' => $report,
            'months' => $report['months'] ?? [],
            'context' => ['month' => $this->month],
            'ranking' => $report && $report['month'] ? $nrw->rankingPeers($this->actor(), $report['month'], $this->regionId) : null,
            'canExport' => $enabled && $this->allows('commercial.export') && $this->allows('commercial.view_nrw'),
            'linksDistricts' => $this->allows('commercial.view'),
        ]);
    }

    protected function resolveDistrict(mixed $id): ?int
    {
        return $id ? (int) $this->scope()->findDistrict($this->actor(), (int) $id)->id : null;
    }
}
