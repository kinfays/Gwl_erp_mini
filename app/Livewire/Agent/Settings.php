<?php

namespace App\Livewire\Agent;

use App\Models\User;
use App\Services\Agent\AgentAccess;
use Illuminate\Support\Facades\Auth;
use Livewire\Component;

/**
 * UAC > Assistant settings (docs/24-agent-platform.md, "The switches"): the master switch and one switch per registered
 * module. Only holders of agent.manage (super_admin) open it; AgentAccess::setSwitch() checks again and writes the audit row.
 */
class Settings extends Component
{
    /** @var array<string, string> optional reason per scope */
    public array $reasons = [];

    public function mount(): void
    {
        abort_unless(app(AgentAccess::class)->mayManage($this->actor()), 403);
    }

    public function turn(string $scope, bool $on): void
    {
        $access = app(AgentAccess::class);
        abort_unless($access->mayManage($this->actor()), 403);
        $this->validate(['reasons.*' => ['nullable', 'string', 'max:255']]);

        $access->setSwitch($scope, $on, $this->actor(), $this->reasons[$scope] ?? null);
        $this->reasons[$scope] = '';
        session()->flash('status', ($scope === 'global' ? 'The master switch' : 'The '.$scope.' assistant').' is now '.($on ? 'on' : 'off').'.');
    }

    public function render()
    {
        return view('livewire.agent.settings', ['status' => app(AgentAccess::class)->status()]);
    }

    protected function actor(): User
    {
        /** @var User $user */
        $user = Auth::user();
        abort_unless($user, 403);

        return $user;
    }
}
