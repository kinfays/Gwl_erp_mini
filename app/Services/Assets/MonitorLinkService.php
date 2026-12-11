<?php

namespace App\Services\Assets;

use App\Models\AuditLog;
use App\Models\IctAsset;
use App\Models\IctAssetTransfer;
use App\Models\Permission;
use App\Models\User;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

/**
 * THE only writer of ict_assets.host_asset_id (the computer a monitor is connected to) and the only place the monitor
 * rules live. It is called only by AssetRecordService, inside its save transaction, so every save path (the form, the
 * computer's detail page, the issue popup, a stock check's Damaged result and its correction) applies the same rules:
 *
 *  - Connect: the computer is a desktop or all-in-one in the monitor's region, Active or In Repair; the monitor is
 *    Active. Only a link that CHANGES is judged. A computer or monitor outside the actor's write scope is a 404.
 *  - While connected the monitor follows the computer's region, district, department, actual location, general use and
 *    holder (the holder only through AssetAssignmentService, as the same kind of change). A holder who cannot be given
 *    the monitor leaves it unassigned with a warning: the computer's save never fails because of it.
 *  - The computer becomes Damaged or Retired, or stops being a desktop or all-in-one: its monitors are released.
 *    In Repair and Lost keep the link.
 *  - The monitor becomes anything but Active, or stops being a monitor: it is released.
 *
 * Released means disconnected, with no holder and no (inherited) general use; its status and location stay.
 * Rows are locked computer first, then monitors, on every path.
 */
class MonitorLinkService
{
    /** The form field a refused link is reported against. */
    public const FIELD = 'form.host_asset_id';

    /** Copied from the computer to its monitors. The holder is followed too, through AssetAssignmentService. */
    public const FOLLOWED = ['region_id', 'district_id', 'department_id', 'actual_location', 'is_general_use'];

    public const REASON_CONNECTED = 'connected';
    public const REASON_DISCONNECTED = 'disconnected_by_user';
    public const REASON_MOVED = 'moved';
    public const REASON_COMPUTER_DAMAGED = 'computer_damaged';
    public const REASON_COMPUTER_RETIRED = 'computer_retired';
    public const REASON_COMPUTER_TYPE = 'computer_type_changed';
    public const REASON_MONITOR_STATUS = 'monitor_status';
    public const REASON_MONITOR_TYPE = 'monitor_type_changed';

    public function __construct(
        protected AssetAssignmentService $assignments,
        protected AssetTransferService $transfers,
    ) {}

    /**
     * Locks an asset for a save, computer first: the computer a monitor is connected to (and the one it is about to be
     * connected to) before the monitor itself. Must be called inside a transaction.
     */
    public function lock(int $assetId, ?int $requestedHostId = null): ?IctAsset
    {
        $current = IctAsset::query()->whereKey($assetId)->value('host_asset_id');
        $hostIds = array_values(array_unique(array_filter(
            [(int) $current, (int) $requestedHostId],
            fn (int $id) => $id > 0 && $id !== $assetId,
        )));

        if ($hostIds !== []) {
            IctAsset::query()->whereKey($hostIds)->orderBy('id')->lockForUpdate()->get(['id']);
        }

        return IctAsset::query()->lockForUpdate()->find($assetId);
    }

    /**
     * Before the row is written: locks, judges a link that is changing and returns the row data a connected or released
     * monitor must be saved with. $data may carry host_asset_id (the link asked for; absent means "leave it").
     *
     * @param  array<string, mixed>  $data
     * @return array{0: array<string, mixed>, 1: MonitorPlan}
     */
    public function prepare(array $data, string $category, ?IctAsset $existing, MonitorOutcome $outcome): array
    {
        $asked = array_key_exists('host_asset_id', $data);
        $requested = $asked ? ((int) $data['host_asset_id'] ?: null) : null;
        unset($data['host_asset_id']);

        if ($existing) {
            $locked = $this->lock((int) $existing->getKey(), $requested)
                ?? throw (new ModelNotFoundException)->setModel(IctAsset::class, [$existing->getKey()]);

            // The same object the caller holds, now holding what the locked row says.
            $existing->setRawAttributes($locked->getAttributes(), true);
        }

        $current = $existing?->host_asset_id;
        $target = $asked ? $requested : $current;
        $isMonitor = $category === IctAsset::DEVICE_CATEGORY_ASSET
            && IctAsset::isMonitorType($data['asset_type'] ?? $existing?->asset_type);
        $active = ($data['status'] ?? $existing?->status ?? IctAsset::STATUS_ACTIVE) === IctAsset::STATUS_ACTIVE;
        $release = null;

        if (! $isMonitor || ! $active) {
            // A NEW link it cannot have is refused; one it already has is released.
            if ($target !== null && $target !== $current) {
                throw ValidationException::withMessages([self::FIELD => $isMonitor
                    ? 'Only an Active monitor can be connected to a computer.'
                    : 'Only a monitor can be connected to a computer.']);
            }

            $target = null;

            if ($current !== null) {
                $release = $isMonitor ? self::REASON_MONITOR_STATUS : self::REASON_MONITOR_TYPE;
            }
        } elseif ($current !== null && $target !== $current) {
            $release = $target === null ? self::REASON_DISCONNECTED : self::REASON_MOVED;
        }

        // A link the person chose (not one a rule is releasing) needs the permission to edit, on records they may change.
        if ($target !== $current && in_array($release, [null, self::REASON_DISCONNECTED, self::REASON_MOVED], true)) {
            $actor = $this->actor();

            abort_unless($actor->hasRoles('super_admin') || $actor->hasPermission('assets.edit'), 403, 'You do not have permission to connect or disconnect monitors.');

            if ($existing && ! AssetRecordService::mayWrite($actor, $existing)) {
                throw (new ModelNotFoundException)->setModel(IctAsset::class, [$existing->getKey()]);
            }

            if ($target !== null) {
                $this->judge($actor, $target, $existing, $existing?->region_id ?? ($data['region_id'] ?? null));
            }
        }

        if ($target !== null) {
            $host = IctAsset::query()->findOrFail($target);

            if ($target === $current) {
                $this->noteWhatCannotChange($data, $existing, $host, $outcome);
            }

            foreach (self::FOLLOWED as $key) {
                $data[$key] = $host->getAttribute($key);
            }

            $data['is_general_use'] = (bool) $host->is_general_use;
            unset($data['assigned_to_employee_id']);
        } elseif ($release !== null) {
            // The person's own disconnect may name a new holder in the same save; a release by rule never does.
            $chosen = $release === self::REASON_DISCONNECTED;
            $data['assigned_to_employee_id'] = $chosen ? ($data['assigned_to_employee_id'] ?? null) : null;
            $data['is_general_use'] = $chosen ? (bool) ($data['is_general_use'] ?? false) : false;
        }

        return [$data, new MonitorPlan($current, $target, $release)];
    }

    /**
     * After the row is written: stores the link with its history on both sides, gives a connected monitor its
     * computer's holder, and brings the monitors of a saved computer into line.
     */
    public function apply(IctAsset $asset, MonitorPlan $plan, ?string $assignmentChange, MonitorOutcome $outcome, bool $newDevice = false): void
    {
        if ($plan->changesLink()) {
            $actor = $this->actor();
            $asset->forceFill(['host_asset_id' => $plan->toHostId])->save();

            if ($plan->fromHostId !== null && ($old = IctAsset::query()->find($plan->fromHostId))) {
                $this->record($asset, $old, IctAssetTransfer::TYPE_DISCONNECTED, $plan->releaseReason ?? self::REASON_DISCONNECTED, $actor);
            }

            if ($plan->toHostId !== null) {
                $this->record($asset, IctAsset::query()->findOrFail($plan->toHostId), IctAssetTransfer::TYPE_CONNECTED, self::REASON_CONNECTED, $actor);
            }

            if (in_array($plan->releaseReason, [self::REASON_MONITOR_STATUS, self::REASON_MONITOR_TYPE], true)) {
                $outcome->released[] = (string) $asset->asset_name;
            }
        }

        if ($plan->toHostId !== null) {
            $this->syncHolder($asset, IctAsset::query()->findOrFail($plan->toHostId), AssetAssignmentService::KIND_REASSIGNED, $this->actor(), $outcome, $newDevice);
        }

        if (! $newDevice) {
            $this->bringMonitorsIntoLine($asset, $assignmentChange, $outcome);
        }
    }

    /** What a save of a computer does to the monitors connected to it. */
    protected function bringMonitorsIntoLine(IctAsset $computer, ?string $assignmentChange, MonitorOutcome $outcome): void
    {
        if ($computer->device_category !== IctAsset::DEVICE_CATEGORY_ASSET) {
            return;
        }

        $monitors = IctAsset::query()->where('host_asset_id', $computer->id)->orderBy('id')->lockForUpdate()->get();

        if ($monitors->isEmpty()) {
            return;
        }

        $actor = $this->actor();
        $reason = match (true) {
            ! IctAsset::isMonitorHostType($computer->asset_type) => self::REASON_COMPUTER_TYPE,
            $computer->status === IctAsset::STATUS_DAMAGED => self::REASON_COMPUTER_DAMAGED,
            $computer->status === IctAsset::STATUS_RETIRED => self::REASON_COMPUTER_RETIRED,
            default => null,
        };

        foreach ($monitors as $monitor) {
            if ($reason !== null) {
                $this->release($monitor, $computer, $reason, $actor, $outcome);
            } else {
                $this->follow($monitor, $computer, $assignmentChange, $actor, $outcome);
            }
        }
    }

    protected function release(IctAsset $monitor, IctAsset $computer, string $reason, User $actor, MonitorOutcome $outcome): void
    {
        if ($monitor->assigned_to_employee_id) {
            $this->assignments->unassign($monitor, $actor);
            $monitor->refresh();
        }

        $monitor->forceFill(['host_asset_id' => null, 'is_general_use' => false])->save();
        $this->record($monitor, $computer, IctAssetTransfer::TYPE_DISCONNECTED, $reason, $actor);
        $outcome->released[] = (string) $monitor->asset_name;
    }

    protected function follow(IctAsset $monitor, IctAsset $computer, ?string $assignmentChange, User $actor, MonitorOutcome $outcome): void
    {
        $before = $monitor->getAttributes();
        $monitor->forceFill([
            ...collect(self::FOLLOWED)->mapWithKeys(fn (string $key) => [$key => $computer->getAttribute($key)])->all(),
            'is_general_use' => (bool) $computer->is_general_use,
        ]);
        $changed = array_keys($monitor->getDirty());

        if ($changed !== []) {
            $monitor->save();
            $this->transfers->logChanges($monitor, $before, $actor->id);

            AuditLog::record(
                action: 'monitor_follow',
                module: Permission::MODULE_ASSETS,
                targetType: 'ict_assets',
                targetId: $monitor->id,
                metadata: ['monitor_id' => $monitor->id, 'computer_id' => $computer->id, 'fields' => $changed, 'actor_user_id' => $actor->id],
            );
        }

        $this->syncHolder($monitor, $computer, $assignmentChange ?: AssetAssignmentService::KIND_REASSIGNED, $actor, $outcome);
    }

    /** Gives the monitor its computer's holder, or leaves it with nobody (and says why) when that person cannot hold it. */
    protected function syncHolder(IctAsset $monitor, IctAsset $computer, string $kind, User $actor, MonitorOutcome $outcome, bool $newDevice = false): void
    {
        $monitor->refresh();

        $target = $computer->is_general_use ? null : ((int) $computer->assigned_to_employee_id ?: null);
        $current = (int) $monitor->assigned_to_employee_id ?: null;

        if ($target !== null && $target !== $current && ($problem = $this->assignments->holderProblem($actor, $target))) {
            $outcome->warnings[] = "{$monitor->asset_name} was left unassigned. {$problem}";
            $target = null;
        }

        if ($target === $current) {
            return;
        }

        if ($newDevice && $current === null) {
            $this->assignments->assign($monitor, $target, $actor, true);
        } else {
            $this->assignments->change($monitor, $target, $kind, $actor);
        }
    }

    /**
     * The rules a NEW link must pass. A computer that does not exist or is outside the actor's write scope is a 404,
     * so another region's computer is never confirmed to exist.
     */
    protected function judge(User $actor, int $hostId, ?IctAsset $monitor, mixed $monitorRegionId): void
    {
        $host = IctAsset::query()->lockForUpdate()->where('device_category', IctAsset::DEVICE_CATEGORY_ASSET)->find($hostId);

        if (! $host || ! AssetRecordService::mayWrite($actor, $host)) {
            throw (new ModelNotFoundException)->setModel(IctAsset::class, [$hostId]);
        }

        $problem = match (true) {
            $host->id === $monitor?->id, ! IctAsset::isMonitorHostType($host->asset_type) => 'A monitor can only be connected to a desktop or an all-in-one.',
            ! in_array($host->status, IctAsset::MONITOR_CONNECTABLE_STATUSES, true) => "{$host->asset_name} is {$host->status}. A monitor can only be connected to a computer that is Active or In Repair.",
            $host->region_id === null || (int) $monitorRegionId !== (int) $host->region_id => "{$host->asset_name} is not in this monitor's region.",
            default => null,
        };

        if ($problem !== null) {
            throw ValidationException::withMessages([self::FIELD => $problem]);
        }
    }

    /**
     * A save that tries to give a connected monitor its own holder or location (a stock-check correction) is told that
     * those follow the computer, instead of the finding vanishing without a word.
     *
     * @param  array<string, mixed>  $data
     */
    protected function noteWhatCannotChange(array $data, IctAsset $monitor, IctAsset $host, MonitorOutcome $outcome): void
    {
        $differs = fn (string $key) => array_key_exists($key, $data)
            && (int) $data[$key] !== (int) $monitor->getAttribute($key)
            && (int) $data[$key] !== (int) $host->getAttribute($key);

        if ($differs('assigned_to_employee_id') || $differs('district_id')) {
            $outcome->warnings[] = "{$monitor->asset_name} is connected to {$host->asset_name}, so its holder and location follow that computer. Change them on the computer, or disconnect the monitor first.";
        }
    }

    /** One history row on each side, and one audit row of ids and a reason code. */
    protected function record(IctAsset $monitor, IctAsset $computer, string $type, string $reason, User $actor): void
    {
        $connected = $type === IctAssetTransfer::TYPE_CONNECTED;
        $text = match ($reason) {
            self::REASON_CONNECTED => 'Connected by a user',
            self::REASON_MOVED => 'Moved to another computer',
            self::REASON_COMPUTER_DAMAGED => 'Computer marked Damaged',
            self::REASON_COMPUTER_RETIRED => 'Computer marked Retired',
            self::REASON_COMPUTER_TYPE => 'Computer is no longer a desktop or all-in-one',
            self::REASON_MONITOR_STATUS => 'Monitor marked '.$monitor->status,
            self::REASON_MONITOR_TYPE => 'Device is no longer a monitor',
            default => 'Disconnected by a user',
        };

        foreach ([[$monitor, $computer], [$computer, $monitor]] as [$own, $other]) {
            $this->transfers->log($own, $type, ['related_asset_id' => $other->id, 'reason' => $text], $actor->id);
        }

        AuditLog::record(
            action: $connected ? 'monitor_connect' : 'monitor_disconnect',
            module: Permission::MODULE_ASSETS,
            targetType: 'ict_assets',
            targetId: $monitor->id,
            metadata: ['monitor_id' => $monitor->id, 'computer_id' => $computer->id, 'reason' => $reason, 'actor_user_id' => $actor->id],
        );
    }

    protected function actor(): User
    {
        $user = Auth::user();

        // Nobody acting, nothing written.
        abort_unless($user instanceof User, 403, 'Sign in to change a monitor connection.');

        return $user;
    }
}
