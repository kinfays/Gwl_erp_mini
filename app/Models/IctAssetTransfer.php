<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One change in an asset's life: who holds it, what state it is in, or where it sits. One row per changed dimension. */
class IctAssetTransfer extends Model
{
    public const TYPE_ASSIGNMENT_CHANGE = 'assignment_change';
    public const TYPE_STATUS_CHANGE = 'status_change';
    public const TYPE_DISTRICT_CHANGE = 'district_change';
    public const TYPE_REPLACEMENT = 'replacement';
    /** A monitor and a computer: one row on each of the two, with the other as related_asset_id. */
    public const TYPE_CONNECTED = 'connected';
    public const TYPE_DISCONNECTED = 'disconnected';

    public const TYPES = [
        self::TYPE_ASSIGNMENT_CHANGE,
        self::TYPE_STATUS_CHANGE,
        self::TYPE_DISTRICT_CHANGE,
        self::TYPE_REPLACEMENT,
        self::TYPE_CONNECTED,
        self::TYPE_DISCONNECTED,
    ];

    protected $table = 'ict_asset_transfers';

    protected $fillable = [
        'ict_asset_id',
        'transfer_type',
        'from_employee_id',
        'to_employee_id',
        'from_status',
        'to_status',
        'from_district_id',
        'to_district_id',
        'related_asset_id',
        'reason',
        'performed_by_user_id',
        'occurred_at',
    ];

    protected $casts = [
        'occurred_at' => 'datetime',
    ];

    public function asset(): BelongsTo
    {
        return $this->belongsTo(IctAsset::class, 'ict_asset_id');
    }

    public function relatedAsset(): BelongsTo
    {
        return $this->belongsTo(IctAsset::class, 'related_asset_id');
    }

    public function fromEmployee(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'from_employee_id');
    }

    public function toEmployee(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'to_employee_id');
    }

    public function fromDistrict(): BelongsTo
    {
        return $this->belongsTo(District::class, 'from_district_id');
    }

    public function toDistrict(): BelongsTo
    {
        return $this->belongsTo(District::class, 'to_district_id');
    }

    public function performedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'performed_by_user_id');
    }

    /** Plain-language line for the History list, e.g. "Status changed: Active -> Damaged (faulty power button)". */
    public function summary(): string
    {
        // "Connected to computer X (Connected by a user)" would say it twice, so a connection shows no reason.
        $reason = filled($this->reason) && $this->transfer_type !== self::TYPE_CONNECTED ? ' ('.trim($this->reason).')' : '';

        return match ($this->transfer_type) {
            self::TYPE_CONNECTED, self::TYPE_DISCONNECTED => $this->connectionLine(),
            self::TYPE_ASSIGNMENT_CHANGE => match (true) {
                $this->from_employee_id && $this->to_employee_id => 'Reassigned from '.$this->employeeName('fromEmployee').' to '.$this->employeeName('toEmployee'),
                (bool) $this->to_employee_id => 'Assigned to '.$this->employeeName('toEmployee'),
                (bool) $this->from_employee_id => 'Unassigned from '.$this->employeeName('fromEmployee'),
                default => 'Assignment changed',
            },
            self::TYPE_STATUS_CHANGE => 'Status changed: '.($this->from_status ?: 'None').' -> '.($this->to_status ?: 'None'),
            self::TYPE_DISTRICT_CHANGE => 'Location changed from '.($this->fromDistrict?->district_name ?: 'no district').' to '.($this->toDistrict?->district_name ?: 'no district'),
            self::TYPE_REPLACEMENT => 'Replacement linked to '.($this->relatedAsset?->asset_name ?: 'another device'),
            default => ucfirst(str_replace('_', ' ', (string) $this->transfer_type)),
        }.$reason;
    }

    /**
     * The same event reads differently on its two sides: the monitor's history names the computer, the computer's names
     * the monitor. Which side a row is on comes from the two devices' types; either may have changed type since (that is
     * one reason for a disconnect), and when the types no longer tell them apart the line names the other device only.
     */
    private function connectionLine(): string
    {
        $mine = $this->asset?->asset_type;
        $theirs = $this->relatedAsset?->asset_type;
        $name = $this->relatedAsset?->asset_name ?: 'another device';
        $connected = $this->transfer_type === self::TYPE_CONNECTED;

        $onMonitor = match (true) {
            IctAsset::isMonitorType($mine) && IctAsset::isMonitorType($theirs),
            IctAsset::isMonitorHostType($mine) && IctAsset::isMonitorHostType($theirs) => null,
            IctAsset::isMonitorType($mine), IctAsset::isMonitorHostType($theirs) => true,
            IctAsset::isMonitorHostType($mine), IctAsset::isMonitorType($theirs) => false,
            default => null,
        };

        return match ($onMonitor) {
            true => ($connected ? 'Connected to computer ' : 'Disconnected from computer ').$name,
            false => 'Monitor '.$name.($connected ? ' connected' : ' disconnected'),
            null => ($connected ? 'Connected to ' : 'Disconnected from ').$name,
        };
    }

    private function employeeName(string $relation): string
    {
        return $this->{$relation}?->full_name ?: 'a former employee';
    }
}
