<?php

namespace App\Livewire\Commercial\Concerns;

use App\Services\Commercial\CommercialKpiService;
use App\Services\Commercial\Vocabulary;
use Livewire\Attributes\Url;

/**
 * The month (an uploaded month of the region on screen; the latest by default) and the Private / Government (MDAs) / All switch (Private
 * by default) shared by the Commercial screens. Only the choice lives here; the months come from CommercialKpiService.
 */
trait PicksMonthAndSegment
{
    #[Url(except: null)]
    public $month = null;

    #[Url(except: 'private')]
    public $segment = 'private';

    public function updatedSegment(): void
    {
        $this->segment = Vocabulary::segment($this->segment);
    }

    /** @return array{region_id: int|null, region_name: string|null, months: list<string>, month: string|null} */
    protected function monthContext(): array
    {
        $kpi = app(CommercialKpiService::class);
        $context = $kpi->context($this->actor(), $this->regionId);
        $this->month = $kpi->monthFor($context, is_string($this->month) ? $this->month : null);
        $this->segment = Vocabulary::segment($this->segment);

        return $context + ['month' => $this->month];
    }
}
