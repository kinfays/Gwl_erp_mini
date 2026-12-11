<?php

namespace App\Services\Assets;

use App\Models\IctAsset;
use App\Models\IctAssetIssueReport;
use App\Models\IctRack;

/**
 * The columns of the five Assets lists (assets, phones, network, reports, racks): which exist, which are locked or off by
 * default, and what each one says as plain text in an export. The Livewire lists and the export controllers both read
 * this, so the screen and the file cannot disagree about a column. Manifest shape: see App\Support\ListColumns.
 */
class AssetListColumns
{
    public const ASSETS = 'assets';

    public const PHONES = 'phones';

    public const NETWORK = 'network';

    public const REPORTS = 'reports';

    public const RACKS = 'racks';

    /** @return array<string, array<string, mixed>> */
    public static function manifest(string $list): array
    {
        return match ($list) {
            self::ASSETS => [
                'asset' => ['label' => 'Asset', 'default' => true, 'locked' => true],
                'type_model' => ['label' => 'Type / Model', 'default' => true],
                'processor' => ['label' => 'Processor', 'default' => true],
                'screen_size' => ['label' => 'Screen Size', 'default' => true],
                'department' => ['label' => 'Department', 'default' => true],
                'location' => ['label' => 'Location', 'default' => true],
                'assigned_to' => ['label' => 'Assigned To', 'default' => true],
                'connected_to' => ['label' => 'Connected To', 'default' => true],
                'status' => ['label' => 'Status', 'default' => true],
                'ups' => ['label' => 'UPS', 'default' => true],
                'actions' => ['label' => 'Actions', 'default' => true, 'locked' => true, 'export' => false],
            ],
            self::PHONES => [
                'device' => ['label' => 'Device', 'default' => true, 'locked' => true],
                'type_model' => ['label' => 'Type / Model', 'default' => true],
                'numbers' => ['label' => 'Numbers', 'default' => true],
                'assigned_to' => ['label' => 'Assigned To', 'default' => true],
                'actual_location' => ['label' => 'Actual Location', 'default' => true],
                'status' => ['label' => 'Status', 'default' => true],
                'actions' => ['label' => 'Actions', 'default' => true, 'locked' => true, 'export' => false],
            ],
            self::NETWORK => [
                'device' => ['label' => 'Device', 'default' => true, 'locked' => true],
                'type_model' => ['label' => 'Type / Model', 'default' => true],
                'network' => ['label' => 'Network', 'default' => true],
                'phone_number' => ['label' => 'Phone Number', 'default' => true],
                // Toggleable but OFF by default, and never written to a file: exported files are downloaded and forwarded.
                'credentials' => ['label' => 'Credentials', 'default' => false, 'export' => false],
                'location' => ['label' => 'Location', 'default' => true],
                'status' => ['label' => 'Status', 'default' => true],
                'actions' => ['label' => 'Actions', 'default' => true, 'locked' => true, 'export' => false],
            ],
            self::REPORTS => [
                'title' => ['label' => 'Title', 'default' => true, 'locked' => true],
                'type' => ['label' => 'Type', 'default' => true],
                'asset' => ['label' => 'Asset', 'default' => true],
                'location' => ['label' => 'Location', 'default' => true],
                'status' => ['label' => 'Status', 'default' => true],
                'date_solved' => ['label' => 'Date Solved', 'default' => true],
                'actions' => ['label' => 'Actions', 'default' => true, 'locked' => true, 'export' => false],
            ],
            self::RACKS => [
                'rack' => ['label' => 'Rack', 'default' => true, 'locked' => true],
                'location' => ['label' => 'Location', 'default' => true],
                'district' => ['label' => 'District', 'default' => true],
                'usage' => ['label' => 'Used / Total U', 'default' => true],
                'devices' => ['label' => 'Devices', 'default' => true],
                'status' => ['label' => 'Status', 'default' => true],
                'actions' => ['label' => 'Actions', 'default' => true, 'locked' => true, 'export' => false],
            ],
            default => throw new \InvalidArgumentException("Unknown list [{$list}]."),
        };
    }

    /** Relations an export must eager-load to build the cells of a list. */
    public static function relations(string $list): array
    {
        return match ($list) {
            self::ASSETS => ['assetModel.manufacturer', 'assignedTo', 'department', 'district', 'region', 'host'],
            self::PHONES => ['assetModel', 'assignedTo'],
            self::NETWORK => ['assetModel', 'district'],
            self::REPORTS => ['asset', 'district', 'region'],
            // The devices (three columns only) give the used U and the device count without a query per rack.
            self::RACKS => ['district', 'region', 'devices:id,rack_id,rack_unit,rack_unit_span'],
        };
    }

    /**
     * What one on-screen column becomes in an export file: heading => the field that fills it. A column that shows
     * several things stacked (name over serial, type over model) is several file columns, so the spreadsheet can be
     * sorted and filtered on each. Order here is the order in the file.
     *
     * @return array<string, string> heading => field id understood by value()
     */
    public static function exportParts(string $list, string $key): array
    {
        return match ($list) {
            self::ASSETS => match ($key) {
                'asset' => ['Asset Name' => 'name', 'Serial Number' => 'serial', 'Asset Tag' => 'tag'],
                'type_model' => ['Type' => 'type', 'Manufacturer' => 'manufacturer', 'Model' => 'model'],
                'processor' => ['Processor' => 'processor'],
                'screen_size' => ['Screen Size (inches)' => 'screen_size'],
                'department' => ['Department' => 'department'],
                // "Actual Location" is where the asset physically is (ict_assets.actual_location, typed in the form), not
                // the district/region it is booked to and not the assignee's work location.
                'location' => ['District' => 'district', 'Region' => 'region', 'Actual Location' => 'location_note'],
                'assigned_to' => ['Assigned To' => 'assigned_to'],
                'connected_to' => ['Connected To' => 'connected_to'],
                'status' => ['Status' => 'status'],
                'ups' => ['On UPS' => 'has_ups', 'UPS Condition' => 'ups_status'],
                default => [],
            },
            self::PHONES => match ($key) {
                'device' => ['Device Name' => 'name', 'Serial Number' => 'serial', 'IMEI' => 'imei'],
                'type_model' => ['Type' => 'type', 'Model' => 'model'],
                'numbers' => ['Device Number' => 'device_number', 'User Number' => 'user_number'],
                'assigned_to' => ['Assigned To' => 'assigned_to'],
                'actual_location' => ['Actual Location' => 'pos_location'],
                'status' => ['Status' => 'status'],
                default => [],
            },
            self::NETWORK => match ($key) {
                'device' => ['Device Name' => 'name', 'Serial Number' => 'serial'],
                'type_model' => ['Type' => 'type', 'Model' => 'model'],
                'network' => ['IP Address' => 'ip', 'SSID' => 'ssid'],
                'phone_number' => ['Phone Number' => 'mifi_number'],
                'location' => ['District' => 'district', 'Location Note' => 'location_note'],
                'status' => ['Status' => 'status'],
                default => [],
            },
            self::REPORTS => match ($key) {
                'title' => ['Title' => 'title'],
                'type' => ['Issue Type' => 'issue_type', 'Issue Subtype' => 'issue_subtype'],
                'asset' => ['Linked Asset' => 'asset_name', 'Asset Serial Number' => 'asset_serial'],
                'location' => ['District' => 'district', 'Region' => 'region'],
                'status' => ['Status' => 'status'],
                'date_solved' => ['Date Solved' => 'date_solved'],
                default => [],
            },
            self::RACKS => match ($key) {
                'rack' => ['Rack' => 'name', 'Code' => 'code'],
                'location' => ['Location' => 'location'],
                'district' => ['District' => 'district', 'Region' => 'region'],
                'usage' => ['Total U' => 'total_units', 'Used U' => 'used_units', 'Free U' => 'free_units'],
                'devices' => ['Devices' => 'device_count'],
                'status' => ['Status' => 'status'],
                default => [],
            },
            default => throw new \InvalidArgumentException("Unknown list [{$list}]."),
        };
    }

    /** The headings an export holds for these column keys, in order. */
    public static function exportHeadings(string $list, array $keys): array
    {
        return array_merge([], ...array_map(fn (string $key) => array_keys(self::exportParts($list, $key)), $keys));
    }

    /** One export row for these column keys, aligned with exportHeadings(). */
    public static function exportRow(string $list, array $keys, IctAsset|IctAssetIssueReport|IctRack $row): array
    {
        $cells = [];

        foreach ($keys as $key) {
            foreach (self::exportParts($list, $key) as $field) {
                $cells[] = self::value($row, $field);
            }
        }

        return $cells;
    }

    /** One plain-text value; '' where it does not apply. */
    protected static function value(IctAsset|IctAssetIssueReport|IctRack $row, string $field): string
    {
        if ($row instanceof IctRack) {
            return match ($field) {
                'name' => (string) $row->name,
                'code' => (string) $row->code,
                'location' => (string) $row->location,
                'district' => (string) $row->district?->district_name,
                'region' => (string) $row->region?->region_name,
                'total_units' => (string) $row->total_units,
                'used_units' => (string) $row->usedUnits(),
                'free_units' => (string) $row->freeUnits(),
                'device_count' => (string) $row->devices->count(),
                'status' => (string) $row->status,
                default => '',
            };
        }

        if ($row instanceof IctAssetIssueReport) {
            return match ($field) {
                'title' => (string) $row->title,
                'issue_type' => (string) $row->issue_type,
                'issue_subtype' => (string) $row->issue_subtype,
                'asset_name' => $row->asset?->asset_name ?: 'Unlinked',
                'asset_serial' => (string) $row->asset?->serial_number,
                'district' => (string) $row->district?->district_name,
                'region' => (string) $row->region?->region_name,
                'status' => (string) $row->status,
                'date_solved' => $row->date_solved?->format('d M Y') ?? '',
                default => '',
            };
        }

        $supportsUps = IctAsset::supportsUps($row->device_category, $row->asset_type);

        return match ($field) {
            'name' => (string) $row->asset_name,
            'serial' => (string) $row->serial_number,
            'imei' => (string) $row->imei,
            'type' => IctAsset::ASSET_TYPES[$row->device_category][$row->asset_type] ?? (string) $row->asset_type,
            'model' => (string) $row->assetModel?->name,
            // The model's manufacturer; the plain-text column the agent fills in is only a fallback for unlinked devices.
            'manufacturer' => (string) ($row->assetModel?->manufacturer?->name ?: $row->manufacturer),
            'department' => (string) $row->department?->department_name,
            'tag' => (string) $row->tag_no,
            'processor' => IctAsset::supportsProcessor($row->device_category, $row->asset_type) ? (string) $row->cpu_name : '',
            'district' => (string) $row->district?->district_name,
            'region' => (string) $row->region?->region_name,
            'location_note' => (string) $row->actual_location,
            'pos_location' => IctAsset::phoneHasActualLocation($row->device_category, $row->asset_type) ? (string) $row->actual_location : '',
            'mifi_number' => IctAsset::networkHasPhoneNumber($row->device_category, $row->asset_type) ? (string) $row->device_phone_number : '',
            'assigned_to' => $row->assigneeLabel(),
            'screen_size' => IctAsset::isMonitorType($row->asset_type) ? IctAsset::formatScreenSize($row->screen_size_inches) : '',
            'connected_to' => $row->host_asset_id ? (string) $row->host?->asset_name : '',
            'status' => (string) $row->status,
            'has_ups' => $supportsUps ? ($row->has_ups ? 'Yes' : 'No') : '',
            'ups_status' => $supportsUps && $row->has_ups ? (string) $row->ups_status : '',
            'device_number' => (string) $row->device_phone_number,
            'user_number' => (string) $row->user_phone_number,
            'ip' => (string) $row->device_ip,
            'ssid' => (string) $row->ssid,
            default => '',
        };
    }
}
