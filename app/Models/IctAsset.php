<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class IctAsset extends Model
{
    use HasFactory;

    public const STATUS_ACTIVE = 'Active';
    public const STATUS_IN_REPAIR = 'In Repair';
    public const STATUS_RETIRED = 'Retired';
    public const STATUS_LOST = 'Lost';
    public const STATUS_DAMAGED = 'Damaged';

    /** Every status a form, filter or report may offer. Add new statuses here, not at each call site. */
    public const STATUSES = [
        self::STATUS_ACTIVE,
        self::STATUS_DAMAGED,
        self::STATUS_IN_REPAIR,
        self::STATUS_RETIRED,
        self::STATUS_LOST,
    ];

    public const UPS_STATUS_WORKING = 'Working';
    public const UPS_STATUS_SPOILED = 'Spoiled';

    public const UPS_STATUSES = [
        self::UPS_STATUS_WORKING,
        self::UPS_STATUS_SPOILED,
    ];

    /**
     * The only asset types whose UPS is tracked. Laptops run on their own battery, and phones and network devices
     * are not on the building UPS, so none of them carry these fields.
     */
    public const UPS_ASSET_TYPES = ['PC', 'AIO', 'Server', 'PRT', 'PTC'];

    /**
     * The only asset types that are mounted in a rack (they carry a rack, a starting U and a height in U): servers, and
     * the network devices built for a cabinet, routers and switches. Access points, MiFi units, P2P radios and 4G
     * routers hang on walls and masts or sit on a desk, so they take no rack space. Add a type here to offer the rack
     * fields for it; nothing else needs to change.
     */
    public const RACK_ASSET_TYPES = ['Server', 'RT', 'SW'];

    /** Computers with a processor to record (printers and photocopiers have none worth tracking here). */
    public const PROCESSOR_ASSET_TYPES = ['PC', 'AIO', 'Laptop', 'Server'];

    /** Phone-category types that record where they physically are (`actual_location`). Assets and network devices all do. */
    public const ACTUAL_LOCATION_PHONE_TYPES = ['POS'];

    /** Network types with a SIM of their own, kept in `device_phone_number`. Phone-category devices have their own field. */
    public const PHONE_NUMBER_NETWORK_TYPES = ['MiFi'];

    /**
     * The asset types that can be assigned to an individual, and so are "unassigned" when nobody holds them: laptops,
     * desktops (PC, AIO), printers and photocopiers (PRT, PTC), phones and SIM cards. Everything else never counts as
     * unassigned: network devices and servers (shared infrastructure) and POS terminals (general use by default; a POS
     * given a holder anyway still shows it). This is the only place that grouping is written (there is no asset-types
     * table; the vocabulary is ASSET_TYPES below). Add a new personally assigned type here.
     */
    public const PERSONALLY_ASSIGNED_TYPES = ['PC', 'AIO', 'Laptop', 'PRT', 'PTC', 'Ph', 'SIM'];

    /**
     * Types that start out as general use (shared, no holder) when a new device of that type is created on the form or
     * imported with the General Use column left blank. It is only a default: the box can be unticked, or "No" typed.
     */
    public const GENERAL_USE_BY_DEFAULT_TYPES = ['CM'];

    /**
     * A screen on its own. It can be connected to a computer (host_asset_id, written only by MonitorLinkService), and
     * while it is it follows that computer's location and holder. It is deliberately in none of the personally-assigned,
     * UPS, processor or rack type lists.
     */
    public const MONITOR_TYPE = 'MON';

    /** The computers a monitor can be connected to: desktops and all-in-ones. */
    public const MONITOR_HOST_TYPES = ['PC', 'AIO'];

    /** The statuses a computer must be in for a monitor to be NEWLY connected to it. */
    public const MONITOR_CONNECTABLE_STATUSES = [self::STATUS_ACTIVE, self::STATUS_IN_REPAIR];

    /** A computer that becomes one of these releases its monitors (In Repair and Lost keep them). */
    public const MONITOR_RELEASING_STATUSES = [self::STATUS_DAMAGED, self::STATUS_RETIRED];

    /** The screen size of a monitor, in inches, at most one decimal place. */
    public const SCREEN_SIZE_MIN = 10;

    public const SCREEN_SIZE_MAX = 100;

    public const DEVICE_CATEGORY_ASSET = 'asset';
    public const DEVICE_CATEGORY_PHONE = 'phone';
    public const DEVICE_CATEGORY_NETWORK = 'network';

    public const DEVICE_CATEGORIES = [
        self::DEVICE_CATEGORY_ASSET,
        self::DEVICE_CATEGORY_PHONE,
        self::DEVICE_CATEGORY_NETWORK,
    ];

    /**
     * Canonical asset_type vocabulary per device_category. Used to populate
     * every form's AssetType/DeviceType dropdown and to bucket dashboard
     * KPI cards (e.g. the "Computers" card = PC + AIO).
     */
    public const ASSET_TYPES = [
        self::DEVICE_CATEGORY_ASSET => [
            'PC' => 'Desktop',
            'AIO' => 'All-in-One',
            'Laptop' => 'Laptop',
            'Server' => 'Server',
            'PRT' => 'Printer',
            'PTC' => 'Photocopier',
            // Receipt/label printer: shared equipment (a counter or a vehicle), so not in PERSONALLY_ASSIGNED_TYPES, and
            // small enough that it is not on the building UPS (not in UPS_ASSET_TYPES). Counted in the Printers card.
            'TPR' => 'Thermal Printer',
            // Shared counter equipment (cash counting): general use by default, so not in PERSONALLY_ASSIGNED_TYPES.
            'CM' => 'Counting Machine',
            // A screen of its own (see MONITOR_TYPE): connected to a desktop or all-in-one, or spare.
            'MON' => 'Monitor',
        ],
        self::DEVICE_CATEGORY_PHONE => [
            'POS' => 'POS Terminal',
            'SIM' => 'SIM Card',
            'Ph' => 'Phone',
        ],
        self::DEVICE_CATEGORY_NETWORK => [
            'RT' => 'Router',
            'SW' => 'Switch',
            'AP' => 'Access Point',
            'MiFi' => 'MiFi',
            'P2P' => 'P2P Radio',
            '4GRT' => '4G Router',
        ],
    ];

    protected $table = 'ict_assets';

    protected $fillable = [
        'asset_name',
        'serial_number',
        'asset_type',
        'device_category',
        'ict_asset_model_id',
        'status',
        'status_reason',
        'has_ups',
        'ups_status',
        'ups_notes',
        'is_general_use',
        'assigned_to_employee_id',
        'department_id',
        'tag_no',
        'region_id',
        'district_id',
        'device_ip',
        'mac_address',
        'hostname',
        'os_name',
        'os_version',
        'cpu_name',
        'ram_gb',
        'bios_version',
        'manufacturer',
        'model_name',
        'last_boot_at',
        'purchased_at',
        'warranty_expires_at',
        'notes',
        'last_seen_at',
        'agent_last_report_at',
        'imei',
        'user_phone_number',
        'device_phone_number',
        'device_username',
        'login_password',
        'ssid',
        'ssid_password',
        'actual_location',
        'rack_id',
        'rack_unit',
        'rack_unit_span',
        'screen_size_inches',
        // host_asset_id is deliberately NOT fillable: only MonitorLinkService writes it.
    ];

    protected $casts = [
        'host_asset_id' => 'integer',
        'screen_size_inches' => 'decimal:1',
        'rack_id' => 'integer',
        'rack_unit' => 'integer',
        'rack_unit_span' => 'integer',
        'ict_asset_model_id' => 'integer',
        'assigned_to_employee_id' => 'integer',
        'department_id' => 'integer',
        'region_id' => 'integer',
        'district_id' => 'integer',
        'has_ups' => 'boolean',
        'is_general_use' => 'boolean',
        'ram_gb' => 'decimal:2',
        'last_boot_at' => 'datetime',
        'purchased_at' => 'date',
        'warranty_expires_at' => 'date',
        'last_seen_at' => 'datetime',
        'agent_last_report_at' => 'datetime',
        'login_password' => 'encrypted',
        'ssid_password' => 'encrypted',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];

    /**
     * Asset names are unique ignoring case and surrounding spaces: this is the comparable form, kept in
     * `asset_name_key` (which carries the unique index) by the saving hook below. Use it, never a LOWER()/TRIM()
     * written elsewhere, so every check agrees with the index.
     */
    public static function nameKey(string $name): string
    {
        return mb_strtolower(trim($name));
    }

    protected static function booted(): void
    {
        static::saving(function (IctAsset $asset) {
            if (! is_string($asset->asset_name)) {
                return;
            }

            $asset->asset_name = trim($asset->asset_name);
            $asset->asset_name_key = self::nameKey($asset->asset_name);
        });
    }

    public static function isPersonallyAssignedType(?string $assetType): bool
    {
        return in_array($assetType, self::PERSONALLY_ASSIGNED_TYPES, true);
    }

    /** An asset needs a holder only if its type is issued to a person AND it is not marked general use. */
    public function requiresAssignee(): bool
    {
        return self::isPersonallyAssignedType($this->asset_type) && ! $this->is_general_use;
    }

    /** Assets that need a holder (personally issued type, not general use). Basis of scopeNeedsAssignee(). */
    public function scopeRequiresAssignee(Builder $query): Builder
    {
        $model = $query->getModel();

        return $query
            ->whereIn($model->qualifyColumn('asset_type'), self::PERSONALLY_ASSIGNED_TYPES)
            ->where(fn (Builder $inner) => $inner
                ->where($model->qualifyColumn('is_general_use'), false)
                ->orWhereNull($model->qualifyColumn('is_general_use')));
    }

    /**
     * THE definition of "unassigned" for dashboards, filters and exports: needs a holder and has none. Network devices,
     * servers, printers and general-use assets are never in it. Use this scope; never write the condition elsewhere.
     */
    public function scopeNeedsAssignee(Builder $query): Builder
    {
        return $query->requiresAssignee()->whereNull($query->getModel()->qualifyColumn('assigned_to_employee_id'));
    }

    /** What to print where the holder goes in plain text (exports): the holder, else General use, else Unassigned. */
    public function assigneeLabel(): string
    {
        return $this->assignedTo?->full_name ?: ($this->is_general_use ? 'General use' : 'Unassigned');
    }

    /** Whether a device of this category and type is one whose UPS is tracked. */
    public static function supportsUps(?string $category, ?string $assetType): bool
    {
        return $category === self::DEVICE_CATEGORY_ASSET && in_array($assetType, self::UPS_ASSET_TYPES, true);
    }

    /** Whether a device of this category and type is one that is mounted in a rack (see RACK_ASSET_TYPES). */
    public static function supportsRack(?string $category, ?string $assetType): bool
    {
        return $category !== null
            && isset(self::ASSET_TYPES[$category][$assetType])
            && in_array($assetType, self::RACK_ASSET_TYPES, true);
    }

    public static function isMonitorType(?string $assetType): bool
    {
        return $assetType === self::MONITOR_TYPE;
    }

    /** Whether a monitor can be connected to a device of this type (a desktop or an all-in-one). */
    public static function isMonitorHostType(?string $assetType): bool
    {
        return in_array($assetType, self::MONITOR_HOST_TYPES, true);
    }

    /**
     * Why this is not an acceptable screen size, or null when it is (a blank is acceptable: the size is optional). THE one
     * rule: the form, AssetRecordService and the upload all ask this.
     */
    public static function screenSizeProblem(mixed $value): ?string
    {
        $text = trim((string) $value);

        if ($text === '') {
            return null;
        }

        $valid = preg_match('/^\d{1,3}(\.\d)?0*$/', $text) === 1
            && (float) $text >= self::SCREEN_SIZE_MIN
            && (float) $text <= self::SCREEN_SIZE_MAX;

        return $valid ? null : 'Enter a screen size from '.self::SCREEN_SIZE_MIN.' to '.self::SCREEN_SIZE_MAX.' inches, with at most one decimal place (for example 23.8).';
    }

    /** "24" or "23.8", '' when there is none: how a screen size is shown and exported. */
    public static function formatScreenSize(mixed $value): string
    {
        return $value === null || $value === '' ? '' : (string) preg_replace('/\.0+$/', '', number_format((float) $value, 1, '.', ''));
    }

    /** The computer a monitor is connected to, if any. */
    public function host(): BelongsTo
    {
        return $this->belongsTo(self::class, 'host_asset_id');
    }

    /** The monitors connected to this computer. */
    public function monitors(): HasMany
    {
        return $this->hasMany(self::class, 'host_asset_id')->orderBy('asset_name');
    }

    /**
     * THE definition of a spare monitor, free to be connected: Active, connected to nothing, held by nobody and not
     * general use. The dashboard card, the list filter, the export and the "connect a monitor" picker all use this.
     */
    public function scopeSpareMonitors(Builder $query): Builder
    {
        $model = $query->getModel();

        return $query
            ->where($model->qualifyColumn('asset_type'), self::MONITOR_TYPE)
            ->where($model->qualifyColumn('status'), self::STATUS_ACTIVE)
            ->whereNull($model->qualifyColumn('host_asset_id'))
            ->whereNull($model->qualifyColumn('assigned_to_employee_id'))
            ->where(fn (Builder $inner) => $inner
                ->where($model->qualifyColumn('is_general_use'), false)
                ->orWhereNull($model->qualifyColumn('is_general_use')));
    }

    /** Whether a device of this category and type is one whose processor is recorded. */
    public static function supportsProcessor(?string $category, ?string $assetType): bool
    {
        return $category === self::DEVICE_CATEGORY_ASSET && in_array($assetType, self::PROCESSOR_ASSET_TYPES, true);
    }

    /** Whether a phone-category device of this type has an "Actual Location" (a POS terminal). */
    public static function phoneHasActualLocation(?string $category, ?string $assetType): bool
    {
        return $category === self::DEVICE_CATEGORY_PHONE && in_array($assetType, self::ACTUAL_LOCATION_PHONE_TYPES, true);
    }

    /** Whether a network device of this type has a "Phone Number" (a MiFi). */
    public static function networkHasPhoneNumber(?string $category, ?string $assetType): bool
    {
        return $category === self::DEVICE_CATEGORY_NETWORK && in_array($assetType, self::PHONE_NUMBER_NETWORK_TYPES, true);
    }

    public function assetModel(): BelongsTo
    {
        return $this->belongsTo(IctAssetModel::class, 'ict_asset_model_id');
    }

    public function assignedTo(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'assigned_to_employee_id');
    }

    /** Every spell anyone held this device, newest first (open row, handovers, unassigns and corrections). */
    public function assignments(): HasMany
    {
        return $this->hasMany(IctAssetAssignment::class, 'ict_asset_id')->orderByDesc('id');
    }

    /**
     * The most recent closed row that ended in a handover or an unassign (never a correction). "Previous assigned to"
     * is DERIVED from this: ict_assets.previous_assigned_to_employee_id is no longer written or read. Eager-load it as
     * 'previousAssignment.employee'.
     */
    public function previousAssignment(): HasOne
    {
        return $this->hasOne(IctAssetAssignment::class, 'ict_asset_id')->ofMany(
            ['id' => 'max'],
            fn (Builder $query) => $query->whereIn('end_reason', IctAssetAssignment::PREVIOUS_REASONS),
        );
    }

    /** The person who held this device before the current holder, from the assignment history. */
    public function previousHolder(): ?Employee
    {
        return $this->previousAssignment?->employee;
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    /** The rack this device is mounted in, if any (only the RACK_ASSET_TYPES carry one). */
    public function rack(): BelongsTo
    {
        return $this->belongsTo(IctRack::class, 'rack_id');
    }

    /** "U12" or "U12-U13" for a mounted device, '' when it has no position. */
    public function rackPositionLabel(): string
    {
        return $this->rack_id ? IctRack::positionLabel($this->rack_unit, $this->rack_unit_span) : '';
    }

    public function region(): BelongsTo
    {
        return $this->belongsTo(Region::class);
    }

    public function district(): BelongsTo
    {
        return $this->belongsTo(District::class);
    }

    public function transfers(): HasMany
    {
        return $this->hasMany(IctAssetTransfer::class, 'ict_asset_id')->orderByDesc('occurred_at')->orderByDesc('id');
    }

    public function maintenanceLogs(): HasMany
    {
        return $this->hasMany(IctAssetMaintenance::class, 'ict_asset_id');
    }

    public function issueReports(): HasMany
    {
        return $this->hasMany(IctAssetIssueReport::class, 'linked_asset_id');
    }

    public function agentReports(): HasMany
    {
        return $this->hasMany(AgentReport::class, 'ict_asset_id');
    }

    /**
     * The Android Enterprise (MDM) record for a phone. Device identity stays on this asset; the MDM row only
     * holds what Google reports.
     */
    public function mdmDevice(): HasOne
    {
        return $this->hasOne(MdmDevice::class, 'ict_asset_id');
    }
}
