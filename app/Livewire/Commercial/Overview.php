<?php

namespace App\Livewire\Commercial;

use App\Livewire\Commercial\Concerns\ScopesCommercialByActor;
use App\Livewire\Concerns\EnforcesModuleAccess;
use Livewire\Component;

/** Commercial > Overview (docs/23-module-commercial.md): the home of the module. */
class Overview extends Component
{
    use EnforcesModuleAccess;
    use ScopesCommercialByActor;

    public function mount(): void
    {
        $this->enforceCommercial();
        $this->guard('commercial.view');
    }

    public function render()
    {
        return view('livewire.commercial.overview', $this->commonView());
    }
}
