<?php

namespace App\Livewire\Distribution;

use App\Livewire\Concerns\EnforcesModuleAccess;
use App\Livewire\Distribution\Concerns\ScopesDistributionByActor;
use App\Services\Commercial\NrwService;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Distribution > Non-revenue water (docs/22-module-distribution.md section 12), VOLUMES ONLY and indicative: supplied, billed
 * and NRW in m3, NRW %, the status and the 12-month trend of the districts the user reaches in Distribution. Every figure is
 * NrwService's (REACH_DISTRIBUTION: the payload carries no money, no estimated share, no customers, no balances and no
 * collection); the reach is DistributionScope's (a district picked for the trend is re-resolved inside it, 404 outside).
 * Needs distribution.view_nrw and the Commercial module.
 */
class Nrw extends Component
{
    use EnforcesModuleAccess;
    use ScopesDistributionByActor;

    #[Url(except: null)]
    public $month = null;

    #[Url(as: 'region', except: null)]
    public $regionId = null;

    #[Url(except: null)]
    public $district = null;

    #[Url(except: false)]
    public $rolling = false;

    public function mount(): void
    {
        $this->enforceDistribution();
        $this->guard('distribution.view_nrw');

        if (! $this->picksRegion()) {
            $this->regionId = null;
        } elseif (! $this->regionId || ! $this->scope()->regions($this->actor())->whereKey($this->regionId)->exists()) {
            $this->regionId = $this->defaultRegionId();
        }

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
        $report = $enabled ? $nrw->report($this->actor(), NrwService::REACH_DISTRIBUTION, $this->regionId, is_string($this->month) ? $this->month : null) : null;
        $this->month = $report['month'] ?? null;

        return view('livewire.distribution.nrw', [
            'enabled' => $enabled,
            'report' => $report,
            'canExport' => $enabled && $this->allows('distribution.export') && $this->allows('distribution.view_nrw'),
        ] + $this->regionView());
    }

    protected function resolveDistrict(mixed $id): ?int
    {
        return $id ? (int) $this->scope()->findDistrict($this->actor(), (int) $id)->id : null;
    }
}
