<?php

namespace App\Livewire\Assets;

use App\Livewire\Assets\Concerns\AnnouncesMonitorOutcome;
use App\Livewire\Assets\Concerns\ScopesAssetsByActor;
use App\Livewire\Concerns\EnforcesModuleAccess;
use App\Models\IctAsset;
use App\Models\IctAssetAssignment;
use App\Models\IctAssetAuditLine;
use App\Models\IctAssetReplacementPolicy;
use App\Services\Assets\AssetAssignmentService;
use App\Services\Assets\AssetDashboardService;
use App\Services\Assets\AssetListQuery;
use App\Services\Assets\AssetRecordService;
use App\Services\Assets\MonitorLinkService;
use App\Services\Assets\RackService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Renderless;
use Livewire\Component;

/**
 * Read-only page for one device, whichever category it belongs to: identity, assignment, lifecycle dates, the repair
 * and issue trail, its change history and the stock-checks it has been through. Network passwords are never loaded.
 * The two things it can change: marking an assignment row as a correction, and (on a desktop or all-in-one) connecting
 * or disconnecting a monitor, which goes through AssetRecordService like any save.
 */
class AssetDetail extends Component
{
    use AnnouncesMonitorOutcome;
    use EnforcesModuleAccess;
    use ScopesAssetsByActor;

    #[Locked]
    public int $assetId;

    public function mount(IctAsset $asset): void
    {
        $this->enforceLivewireModule('assets');

        // Same reading rule as the lists: a regional ICT user cannot open another region's device.
        abort_unless($this->scopeAssetsForViewing(IctAsset::query())->whereKey($asset->id)->exists(), 404);

        $this->assetId = $asset->id;
    }

    /** The history row the admin "mark as correction" panel is open for (null = closed). */
    public ?int $correctingId = null;

    public string $correctionCode = '';

    /** The spare monitor picked in the "Connect a spare monitor" field. */
    public ?int $spareMonitorId = null;

    /** assets.edit, on a device the actor may change (their own region for a scoped ICT user). */
    protected function canManageMonitors(?int $regionId): bool
    {
        $user = $this->actor();

        return ($user->hasRoles('super_admin') || $user->hasPermission('assets.edit')) && $this->actorCanModifyInRegion($regionId);
    }

    /** This page's computer, re-read inside the actor's write scope; 404 outside it, 403 without assets.edit. */
    protected function computerForWriting(): IctAsset
    {
        $user = $this->actor();
        abort_unless($user->hasRoles('super_admin') || $user->hasPermission('assets.edit'), 403);

        return $this->scopeAssetsForActor(IctAsset::query())
            ->where('device_category', IctAsset::DEVICE_CATEGORY_ASSET)
            ->findOrFail($this->assetId);
    }

    /**
     * Spare monitors in this computer's region, 20 at most. The save judges the posted id again.
     *
     * @return array<int, array{value: int, label: string, description: string}>
     */
    #[Renderless]
    public function searchSpareMonitors(string $term = ''): array
    {
        $computer = $this->computerForWriting();
        $term = trim(mb_substr($term, 0, 100));

        return $this->scopeAssetsForActor(IctAsset::query())
            ->spareMonitors()
            ->where('device_category', IctAsset::DEVICE_CATEGORY_ASSET)
            ->where('region_id', $computer->region_id ?? 0)
            ->when($term !== '', function (Builder $query) use ($term) {
                $like = AssetListQuery::like($term);

                $query->where(fn (Builder $inner) => $inner
                    ->whereRaw("asset_name LIKE ? ESCAPE '!'", [$like])
                    ->orWhereRaw("serial_number LIKE ? ESCAPE '!'", [$like])
                    ->orWhereRaw("tag_no LIKE ? ESCAPE '!'", [$like]));
            })
            ->with('district')
            ->orderBy('asset_name')
            ->limit(20)
            ->get()
            ->map(fn (IctAsset $monitor) => [
                'value' => $monitor->id,
                'label' => (string) $monitor->asset_name,
                'description' => implode(' · ', array_filter([
                    'Serial: '.($monitor->serial_number ?: 'none'),
                    $monitor->screen_size_inches ? IctAsset::formatScreenSize($monitor->screen_size_inches).'"' : null,
                    $monitor->district?->district_name,
                ])),
            ])
            ->all();
    }

    public function connectMonitor(AssetRecordService $records): void
    {
        $computer = $this->computerForWriting();
        $this->resetErrorBag('spareMonitorId');

        if (! $this->spareMonitorId) {
            $this->addError('spareMonitorId', 'Pick a spare monitor first.');

            return;
        }

        $monitor = $this->scopeAssetsForActor(IctAsset::query())
            ->where('device_category', IctAsset::DEVICE_CATEGORY_ASSET)
            ->findOrFail($this->spareMonitorId);

        // This field offers spare monitors only; one taken or changed since it was listed is not silently moved.
        if (! IctAsset::query()->spareMonitors()->whereKey($monitor->id)->exists()) {
            $this->addError('spareMonitorId', "{$monitor->asset_name} is no longer a spare monitor.");

            return;
        }

        try {
            $records->save(['host_asset_id' => $computer->id], IctAsset::DEVICE_CATEGORY_ASSET, $monitor);
        } catch (ValidationException $e) {
            $this->addError('spareMonitorId', $e->errors()[MonitorLinkService::FIELD][0] ?? collect($e->errors())->flatten()->first());

            return;
        }

        $this->spareMonitorId = null;
        $this->dispatch('toast', type: 'success', message: "{$monitor->asset_name} connected.");
        $this->announceMonitorOutcome($records->monitorOutcome());
    }

    public function disconnectMonitor(int $monitorId, AssetRecordService $records): void
    {
        $computer = $this->computerForWriting();

        // Only a monitor of THIS computer: an id from the browser is never trusted on its own.
        $monitor = $this->scopeAssetsForActor(IctAsset::query())
            ->where('host_asset_id', $computer->id)
            ->findOrFail($monitorId);

        $records->save(['host_asset_id' => null], IctAsset::DEVICE_CATEGORY_ASSET, $monitor);

        $this->dispatch('toast', type: 'success', message: "{$monitor->asset_name} disconnected. It is now unassigned.");
        $this->announceMonitorOutcome($records->monitorOutcome());
    }

    protected function canCorrectAssignments(): bool
    {
        $user = $this->actor();

        return $user->hasRoles('super_admin') || $user->hasPermission('assets.correct_assignments');
    }

    public function startCorrecting(int $assignmentId): void
    {
        abort_unless($this->canCorrectAssignments(), 403);

        // Resolved inside THIS asset's own history: a row id from the browser is never trusted on its own.
        $row = IctAssetAssignment::query()->where('ict_asset_id', $this->assetId)->findOrFail($assignmentId);

        $this->correctingId = $row->id;
        $this->correctionCode = '';
        $this->resetErrorBag();
    }

    public function cancelCorrecting(): void
    {
        $this->correctingId = null;
        $this->correctionCode = '';
        $this->resetErrorBag();
    }

    public function confirmCorrecting(AssetAssignmentService $assignments): void
    {
        abort_unless($this->canCorrectAssignments(), 403);
        abort_unless($this->correctingId, 404);

        $this->validate(['correctionCode' => ['required', Rule::in(array_keys(IctAssetAssignment::CORRECTION_CODES))]], [
            'correctionCode.required' => 'Choose why this entry is a correction.',
        ]);

        $row = IctAssetAssignment::query()->where('ict_asset_id', $this->assetId)->findOrFail($this->correctingId);
        $assignments->markRowCorrected($row, $this->correctionCode);

        $this->cancelCorrecting();
        $this->dispatch('toast', type: 'success', message: 'Marked as a correction. It no longer counts as the previous holder.');
    }

    public function render()
    {
        $asset = IctAsset::query()
            ->with(['assetModel.manufacturer', 'assignedTo', 'previousAssignment.employee', 'department', 'district', 'region', 'rack', 'host', 'monitors.assetModel.manufacturer'])
            ->findOrFail($this->assetId);

        $category = $asset->device_category;
        $purchased = $asset->purchased_at;
        $years = IctAssetReplacementPolicy::yearsFor((string) $asset->asset_type);
        $due = $purchased?->copy()->addYears($years);
        $today = now()->startOfDay();

        return view('livewire.assets.asset-detail', [
            'asset' => $asset,
            'typeLabel' => IctAsset::ASSET_TYPES[$category][$asset->asset_type] ?? $asset->asset_type,
            'listRoute' => AssetDashboardService::CATEGORY_ROUTES[$category] ?? 'assets.assets',
            'ageYears' => $purchased ? (int) $purchased->diffInYears($today, true) : null,
            'replacementYears' => $years,
            'replacementDue' => $due,
            'replacementOverdue' => $due && $due->lt($today),
            'warrantyState' => match (true) {
                ! $asset->warranty_expires_at => null,
                $asset->warranty_expires_at->lt($today) => 'Expired',
                default => 'Active',
            },
            // Same viewing rule as the asset itself (mount() already refused anyone who may not see this device).
            'assignments' => $asset->assignments()->with(['employee', 'recordedBy'])->limit(100)->get(),
            'canViewRacks' => RackService::mayView($this->actor()),
            'showMonitorsPanel' => $category === IctAsset::DEVICE_CATEGORY_ASSET
                && (IctAsset::isMonitorHostType($asset->asset_type) || $asset->monitors->isNotEmpty()),
            'canManageMonitors' => $this->canManageMonitors($asset->region_id),
            'canConnectMonitor' => IctAsset::isMonitorHostType($asset->asset_type)
                && in_array($asset->status, IctAsset::MONITOR_CONNECTABLE_STATUSES, true),
            'canCorrectAssignments' => $this->canCorrectAssignments(),
            'correctionCodes' => IctAssetAssignment::CORRECTION_CODES,
            'maintenance' => $asset->maintenanceLogs()->latest()->limit(25)->get(),
            'maintenanceTotal' => $asset->maintenanceLogs()->count(),
            'issues' => $asset->issueReports()->latest()->limit(25)->get(),
            'transfers' => $asset->transfers()->with(['asset', 'fromEmployee', 'toEmployee', 'fromDistrict', 'toDistrict', 'relatedAsset'])->limit(50)->get(),
            'auditLines' => IctAssetAuditLine::query()
                ->where('ict_asset_id', $asset->id)
                ->whereNotNull('result')
                ->with('audit')
                ->latest('verified_at')
                ->limit(10)
                ->get(),
        ]);
    }

    /** The names on the screen, so a message reads like the form. */
    protected function validationAttributes(): array
    {
        return [
            'correctionCode' => 'correction reason',
        ];
    }
}
