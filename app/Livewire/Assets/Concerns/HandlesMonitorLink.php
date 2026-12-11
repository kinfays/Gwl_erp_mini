<?php

namespace App\Livewire\Assets\Concerns;

use App\Models\IctAsset;
use App\Services\Assets\AssetListQuery;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Renderless;

/**
 * The monitor fields of the Assets form: "Connected to computer" and "Screen size (inches)". While a computer is picked,
 * the holder, department, location, actual location and general use are only shown (they follow the computer) and are
 * left out of what is saved. Only the choreography lives here; the rules (what may be connected to what, what follows,
 * what releases a monitor) are MonitorLinkService's, reached through AssetRecordService, so they hold for every writer.
 * Needs a CATEGORY constant, a `form` array, $editingAssetId, AsksAssignmentChangeReason and ScopesAssetsByActor.
 *
 * A person who may not edit assets (assets.edit) is not shown the picker, and the link is taken out of what is saved.
 */
trait HandlesMonitorLink
{
    /** The computer the monitor was connected to when the form was opened. Locked: the browser cannot claim otherwise. */
    #[Locked]
    public ?int $originalHostId = null;

    /** The form's monitor keys for an asset being edited, or for a blank form. @return array<string, mixed> */
    protected function monitorFormValues(?IctAsset $asset = null): array
    {
        $this->originalHostId = $asset?->host_asset_id;

        return [
            'host_asset_id' => $asset?->host_asset_id,
            'screen_size_inches' => IctAsset::formatScreenSize($asset?->screen_size_inches),
        ];
    }

    protected function formIsMonitor(): bool
    {
        return IctAsset::isMonitorType((string) ($this->form['asset_type'] ?? ''));
    }

    protected function mayLinkMonitors(): bool
    {
        $user = $this->actor();

        return $user->hasRoles('super_admin') || $user->hasPermission('assets.edit');
    }

    /** The form is for a monitor with a computer picked: the fields that follow the computer are not the user's to set. */
    protected function formMonitorConnected(): bool
    {
        return $this->formIsMonitor() && filled($this->form['host_asset_id'] ?? null);
    }

    /** The region a computer must be in: the monitor's own, or the actor's for a new one (a save stamps it). */
    protected function monitorRegionId(): ?int
    {
        $own = $this->editingAssetId
            ? IctAsset::query()->whereKey($this->editingAssetId)->value('region_id')
            : null;

        return $own ? (int) $own : $this->actorRegionId();
    }

    /**
     * Computers the monitor may be connected to: desktops and all-in-ones, Active or In Repair, in the monitor's region,
     * inside the actor's write scope. 20 at most. The save judges the posted id again.
     *
     * @return array<int, array{value: int, label: string, description: string}>
     */
    #[Renderless]
    public function searchComputers(string $term = ''): array
    {
        abort_unless($this->mayLinkMonitors(), 403);

        $term = trim(mb_substr($term, 0, 100));

        return $this->scopeAssetsForActor(IctAsset::query())
            ->where('device_category', self::CATEGORY)
            ->whereIn('asset_type', IctAsset::MONITOR_HOST_TYPES)
            ->whereIn('status', IctAsset::MONITOR_CONNECTABLE_STATUSES)
            ->where('region_id', $this->monitorRegionId() ?? 0)
            ->when($term !== '', function (Builder $query) use ($term) {
                $like = AssetListQuery::like($term);

                $query->where(fn (Builder $inner) => $inner
                    ->whereRaw("asset_name LIKE ? ESCAPE '!'", [$like])
                    ->orWhereRaw("serial_number LIKE ? ESCAPE '!'", [$like])
                    ->orWhereRaw("tag_no LIKE ? ESCAPE '!'", [$like]));
            })
            ->with(['assignedTo', 'district'])
            ->orderBy('asset_name')
            ->limit(20)
            ->get()
            ->map(fn (IctAsset $computer) => [
                'value' => $computer->id,
                'label' => (string) $computer->asset_name,
                'description' => implode(' · ', array_filter([
                    'Serial: '.($computer->serial_number ?: 'none'),
                    $computer->district?->district_name,
                    $computer->assigneeLabel(),
                ])),
            ])
            ->all();
    }

    /**
     * Picking a computer puts the holder back to what the record has (it will follow the computer, so no handover
     * question applies). Clearing it on a monitor that WAS connected starts it as a spare: nobody, not general use.
     */
    public function updatedFormHostAssetId($value): void
    {
        if (filled($value)) {
            $this->form['assigned_to_employee_id'] = $this->originalAssigneeId;

            return;
        }

        $this->form['host_asset_id'] = null;

        if ($this->originalHostId) {
            $this->form['assigned_to_employee_id'] = null;
            $this->form['is_general_use'] = false;
        }
    }

    /** @return array<string, array<int, mixed>> */
    protected function monitorFormRules(): array
    {
        return [
            // Which computer is allowed is judged by the service (a computer out of reach is a 404, not a field error).
            'form.host_asset_id' => ['nullable', 'integer'],
            'form.screen_size_inches' => ['nullable', function (string $attribute, mixed $value, Closure $fail) {
                if ($this->formIsMonitor() && ($problem = IctAsset::screenSizeProblem($value))) {
                    $fail($problem);
                }
            }],
        ];
    }

    /**
     * What is handed to AssetRecordService::save(): the validated form without the link for a person who may not edit,
     * and, for a connected monitor, without everything it takes from its computer.
     *
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    protected function monitorPayload(array $validated, ?IctAsset $existing): array
    {
        if (! $this->mayLinkMonitors()) {
            unset($validated['host_asset_id']);
        }

        if (! $this->formMonitorConnected()) {
            return $validated;
        }

        unset($validated['assigned_to_employee_id'], $validated['is_general_use'], $validated['department_id'], $validated['district_id'], $validated['actual_location']);

        // An existing monitor keeps its region (or takes the computer's), never the editor's.
        if ($existing?->region_id) {
            unset($validated['region_id']);
        }

        return $validated;
    }

    /** Picking a type that is not a monitor drops what was entered for one. Call it when `form.asset_type` changes. */
    protected function clearMonitorFieldsUnlessMonitor(): void
    {
        if (! $this->formIsMonitor()) {
            $this->form['host_asset_id'] = null;
            $this->form['screen_size_inches'] = '';
        }
    }

    /** @return array<string, mixed> */
    protected function monitorViewData(): array
    {
        $isMonitor = $this->showForm && $this->formIsMonitor();
        $hostId = $isMonitor ? (int) ($this->form['host_asset_id'] ?? 0) : 0;
        $host = $hostId
            ? $this->scopeAssetsForViewing(IctAsset::query())->with(['assignedTo', 'department', 'district'])->find($hostId)
            : null;

        return [
            'formIsMonitor' => $isMonitor,
            'canLinkMonitors' => $this->mayLinkMonitors(),
            'monitorHost' => $host,
        ];
    }
}
