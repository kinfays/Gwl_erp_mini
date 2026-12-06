<?php

namespace App\Services\Agent;

use App\Models\AgentRun;
use App\Models\AgentSwitch;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * THE ONLY place that decides whether an assistant is available (docs/24-agent-platform.md, "The switches"). Every screen,
 * Livewire action, queued job, command, download route and document renderer asks allows() (or available() where there is
 * no user). An assistant runs for a person in module M only when ALL of these hold:
 *  1. the deploy flags: gwl.agent_enabled AND the module's own flags (AgentModule::deployFlags());
 *  2. the master switch (agent_switches scope `global`) is on;
 *  3. the module's switch (scope = module slug) is on;
 *  4. the person may use it (AgentModule::userMayUse(): use permission, module access, reach).
 * The switches are read from the database EVERY time (one indexed read of at most two rows, no cache), so a long-running
 * queue worker can never act on a value it read earlier. A missing row is off. Never test a switch anywhere else, and never
 * read one through config().
 */
class AgentAccess
{
    public const MANAGE_PERMISSION = 'agent.manage';

    public function __construct(protected AgentModuleRegistry $modules) {}

    public function platformDeployed(): bool
    {
        return (bool) config('gwl.agent_enabled');
    }

    public function moduleDeployed(string $module): bool
    {
        $found = $this->modules->find($module);

        if (! $found || ! $this->platformDeployed()) {
            return false;
        }

        foreach ($found->deployFlags() as $key) {
            if (! config($key)) {
                return false;
            }
        }

        return true;
    }

    /** Both runtime switches (master and module) are on. */
    public function switchedOn(string $module): bool
    {
        if (! $this->modules->has($module)) {
            return false;
        }

        $rows = AgentSwitch::query()->whereIn('scope', [AgentSwitch::GLOBAL, $module])->pluck('enabled', 'scope');

        return (bool) ($rows[AgentSwitch::GLOBAL] ?? false) && (bool) ($rows[$module] ?? false);
    }

    /** Deployed and switched on, whoever asks (queued jobs and prune decisions that have no person). */
    public function available(string $module): bool
    {
        return $this->moduleDeployed($module) && $this->switchedOn($module);
    }

    public function allows(?User $user, string $module): bool
    {
        if (! $user || ! $user->is_active || ! $this->available($module)) {
            return false;
        }

        return (bool) $this->modules->find($module)?->userMayUse($user);
    }

    /** May this person see and use the central Assistant settings page (super_admin only by the grants). */
    public function mayManage(?User $user): bool
    {
        return $user !== null && ($user->isSuperAdmin() || $user->hasPermission(self::MANAGE_PERMISSION));
    }

    /**
     * Turns a switch on or off and writes one audit row (scope, from -> to, actor, reason; no other text). $actor is null
     * for the emergency command. Turning a switch off also cancels the runs of that scope that have not finished (the
     * job re-checks anyway). Refuses an unknown scope: only `global` and registered modules have switches.
     */
    public function setSwitch(string $scope, bool $on, ?User $actor, ?string $reason = null): AgentSwitch
    {
        if ($scope !== AgentSwitch::GLOBAL && ! $this->modules->has($scope)) {
            throw ValidationException::withMessages(['scope' => 'There is no assistant called "'.$scope.'".']);
        }

        if ($actor !== null && ! $this->mayManage($actor)) {
            abort(403, 'Only a super admin can switch the assistants on or off.');
        }

        $reason = $reason === null ? null : mb_substr(trim($reason), 0, 255);

        $switch = DB::transaction(function () use ($scope, $on, $actor, $reason) {
            $row = AgentSwitch::query()->where('scope', $scope)->lockForUpdate()->first()
                ?? AgentSwitch::query()->create(['scope' => $scope, 'enabled' => false]);
            $from = (bool) $row->enabled;

            $row->forceFill([
                'enabled' => $on,
                'changed_by_user_id' => $actor?->getKey(),
                'changed_at' => now(),
                'reason' => $reason !== '' ? $reason : null,
            ])->save();

            if (! $on) {
                AgentRun::query()
                    ->whereIn('status', AgentRun::WORKING)
                    ->when($scope !== AgentSwitch::GLOBAL, fn ($query) => $query->where('module', $scope))
                    ->update(['status' => AgentRun::CANCELLED, 'end_code' => 'switched_off', 'finished_at' => now()]);
            }

            AuditLog::record(
                $on ? 'agent_switch_on' : 'agent_switch_off',
                'agent',
                'agent_switch',
                $row->id,
                ['enabled' => $from],
                ['enabled' => $on],
                ['scope' => $scope, 'actor' => $actor ? 'user' : 'command', 'reason' => $row->reason]
            );

            return $row;
        });

        return $switch->fresh();
    }

    /**
     * What the central page shows: the master switch and one row per REGISTERED module.
     *
     * @return array{global: array, modules: list<array>}
     */
    public function status(): array
    {
        $rows = AgentSwitch::query()->with('changedBy:id,full_name')->get()->keyBy('scope');
        $describe = fn (?AgentSwitch $row) => [
            'enabled' => (bool) $row?->enabled,
            'changed_at' => $row?->changed_at,
            'changed_by' => $row?->changed_by_user_id ? ($row->changedBy?->full_name ?? 'A deleted user') : ($row?->changed_at ? 'Command line' : null),
            'reason' => $row?->reason,
        ];

        $modules = [];

        foreach ($this->modules->all() as $slug => $module) {
            $modules[] = [
                'slug' => $slug,
                'label' => $module->label(),
                'deployed' => $this->moduleDeployed($slug),
                'deploy_flags' => collect($module->deployFlags())->mapWithKeys(fn (string $key) => [$key => (bool) config($key)])->all(),
                'data_categories' => $module->dataCategories(),
            ] + $describe($rows[$slug] ?? null);
        }

        return [
            'global' => ['deployed' => $this->platformDeployed()] + $describe($rows[AgentSwitch::GLOBAL] ?? null),
            'modules' => $modules,
        ];
    }
}
