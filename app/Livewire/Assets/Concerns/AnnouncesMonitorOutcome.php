<?php

namespace App\Livewire\Assets\Concerns;

use App\Services\Assets\MonitorOutcome;

/** After a save: a toast naming the monitors it released, and anything it could not carry over to them. */
trait AnnouncesMonitorOutcome
{
    protected function announceMonitorOutcome(MonitorOutcome $outcome): void
    {
        if ($message = $outcome->message()) {
            $this->dispatch('toast', type: 'warning', message: $message);
        }
    }
}
