# ICT Assets Module

## What this module adds

- `assets` module integrated into ERP navigation and dashboard.
- Asset inventory with:
  - search and filters (status, category, district). Super admin and the Head Office ICT team see every region (the district filter lists all districts, labelled with their region); a regional ICT user sees only their own region. Editing stays in the user's own region,
  - create/edit form,
  - "Last Seen" health indicator:
    - `🟢` seen in last 24 hours,
    - `🟡` seen in last 7 days,
    - `🔴` stale or never seen.
- Maintenance log workflow.
- Issue reporting workflow.
- Super-admin Agent Reports tab:
  - matched/unmatched filters,
  - unmatched row highlighting,
  - manual link from report to existing asset.

## Agent API endpoint

- `POST /api/agent/report`
- Auth: `Authorization: Bearer <api_token>`
- Payload fields:
  - `hostname` (required)
  - `serial_number`, `mac_address`, `os_name`, `os_version`, `cpu_name`, `ram_gb`,
    `logged_on_user`, `last_boot_time`, `manufacturer`, `model`, `bios_version`
- Matching order:
  - Serial number OR hostname OR MAC address.
- Result:
  - Always logs a row to `agent_reports`.
  - If matched, updates telemetry on `ict_assets`.
  - Returns:
    - `{ "status": "ok", "asset_id": <id|null>, "matched": true|false }`

## Token provisioning

Generate and assign an API token to a user:

```bash
php artisan tinker
```

```php
$user = App\Models\User::query()
    ->where('email', 'superadmin@ml.local') // replace with an existing super_admin or ict_team email
    ->first();

if (! $user) {
    throw new RuntimeException('User not found. Check email first.');
}

$token = bin2hex(random_bytes(30));
$user->update(['api_token' => $token]);
$token;
```

Use the returned token in the PowerShell script.

## Agent script

- Script path: `docs/agents/ict_agent.ps1`
- Example:

```powershell
powershell -ExecutionPolicy Bypass -File .\docs\agents\ict_agent.ps1 `
  -BaseUrl "https://your-erp-host" `
  -ApiToken "paste-token-here"
```

## Defender-safe deployment guidance

- Keep script source transparent (no obfuscation, no encoded payloads).
- Sign scripts with your org code-signing certificate.
- Distribute from trusted internal channels only (Intune, GPO, SCCM, signed package).
- Use allow-listing policies for signed scripts/publisher rules instead of disabling Defender.

## Fields that belong to one type

| Field | Type | Column | Notes |
|---|---|---|---|
| Actual Location | POS Terminal (Phones) | `ict_assets.actual_location` | optional, max 255. Asset and network devices of every type have it too |
| Phone Number | MiFi (Network) | `ict_assets.device_phone_number` | the SIM in the MiFi; optional, max 30, text. Phones keep their own Device Phone Number |

The forms show each field only for its type. The rule is enforced in `AssetRecordService`
(`normalisePosLocation()`, `normaliseNetworkPhoneNumber()`, the types in `IctAsset::ACTUAL_LOCATION_PHONE_TYPES` and
`PHONE_NUMBER_NETWORK_TYPES`): a value for another type is not stored, and changing the type clears it. Both appear on the
device view page, in the Phones / Network column picker and exports, and in the list search. Audit rows never hold a phone
number (user or device), only the other fields.

## Monitors

A monitor is an asset of type `MON` (`IctAsset::MONITOR_TYPE`), listed on the Assets list and in the Computers tab of the
model catalogue. It can be **connected** to one desktop or all-in-one (`IctAsset::MONITOR_HOST_TYPES` = `PC`, `AIO`); a
computer can have several. A monitor is not a personally assigned type and has no UPS, processor or rack fields.

| Column | Meaning |
|---|---|
| `ict_assets.host_asset_id` | the computer the monitor is connected to (`host()` / `monitors()`), NULL when not connected |
| `ict_assets.screen_size_inches` | `decimal(4,1)`, optional, monitors only |

A **spare** monitor (`IctAsset::scopeSpareMonitors()`) is Active, not connected, has no holder and is not marked general use.

### The rules

`MonitorLinkService` is the only writer of `host_asset_id` and the only place these rules live. It is called only by
`AssetRecordService`, inside the save transaction, with the computer's row locked before its monitors. So the form, the
computer's page, the issue-report popup, a stock check's Damaged result and its correction all behave the same.

| When | What happens |
|---|---|
| Connecting | The computer must be a desktop or all-in-one, Active or In Repair, in the monitor's region; the monitor must be Active. Only a link that changes is judged. Needs `assets.edit`. A computer or monitor outside the user's region answers 404 |
| While connected | The monitor takes the computer's region, district, department, actual location, general use and holder, on every save of the computer |
| The computer's holder changes | The monitor's holder changes with it, through `AssetAssignmentService`, as the same kind (reassigned or correction) |
| That person is inactive, or outside a regional ICT user's region | The monitor is left unassigned and the user is warned. The computer is saved anyway |
| The computer becomes Damaged or Retired, or stops being a desktop or all-in-one | Its monitors are released |
| The computer is In Repair or Lost | The link stays. A monitor on a **Lost** computer is listed under Needs Attention |
| The monitor becomes anything but Active, or stops being a monitor | It is released |

**Released** means disconnected and with no holder. The "general use" flag it took from the computer is cleared too, so an
Active released monitor counts as spare. Its status, district, department and actual location stay. When a person
disconnects a monitor on its own form they may choose a new holder in the same save.

A stock-check correction that gives a connected monitor a different holder or district does not apply them (they follow the
computer) and says so in a warning.

A connected monitor, and a computer with monitors, cannot be deleted.

### History and audit

Connecting and disconnecting write a history row on **both** devices (`ict_asset_transfers`, types `connected` and
`disconnected`, `related_asset_id` = the other device) with a reason such as "Computer marked Damaged". The audit actions
are `monitor_connect`, `monitor_disconnect` and `monitor_follow`, holding ids, a reason code and field names only.

### On screen

- **Monitor form:** "Connected to computer" search (computers the monitor could be connected to). While one is chosen,
  holder, department, location, actual location and general use are read-only. The picker is not shown without `assets.edit`.
- **Computer page:** a Monitors panel to list, disconnect, and connect a spare monitor.
- After a save that releases monitors, a toast names them.
- **Assets list:** filter *Monitors: connected / spare*, a screen size filter (only sizes that exist in what the user can
  see), and the columns **Screen Size** and **Connected To** (in the Excel and PDF export too). They are on by default; a
  saved or bookmarked column selection does not gain them by itself.
- **Dashboard:** no card or district column of their own. Monitors are not counted as computers, but the district
  breakdown's *Total Assets* includes them.

**Screen size:** 10 to 100 inches, at most one decimal (`IctAsset::screenSizeProblem()`, used by the form, the service and
the upload). `AssetRecordService` clears it for any other type and stores a blank as NULL.

## Upload (Assets, Phones, Network)

**Assets > Upload** (sidebar, and an "Upload ..." button on the Assets, Phones and Network lists) creates many records at
once from an Excel sheet. There is one tab per type; each has the same flow as the Staff import: download the template,
choose the file, **Preview**, then **Run Import**. It is create-only: it never changes or deletes a record.

| Tab | Route (old Assets URL kept) | Creates | Audit action |
|---|---|---|---|
| Assets | `assets.import` (`/assets/import`) | desktops, laptops, printers, servers... | `import_assets` |
| Phones | `assets.import.phones` | Phone, POS Terminal, SIM Card | `import_phones` |
| Network | `assets.import.network` | Router, Switch, Access Point, MiFi, P2P Radio, 4G Router | `import_network` |

**Who:** `assets.import` AND `assets.create` (super_admin always), the same for all three; there is no per-type
permission. The region is always the importer's own (a Location must be a district of it); there is no region column.

**Where the code is:** one service, `AssetImportService`, with a per-type profile (`AssetImportProfile`: columns, text
columns, staged-file folder, audit action, session key). `analyze()` is the only place a row is judged; preview, the issue
list and confirm all call it, and confirm re-reads the stored file (the session holds only its token, bound to the user
and to the type: the file sits in the folder of its type, so a Phones token opens nothing under Network). Rows are written
through `AssetRecordService::save(..., $audit = false)` and `AssetAssignmentService`, with ONE audit row of counts and a
batch id per import (never a name, serial, IMEI, holder or file name).

**The workbook:** `.xlsx` only, up to `GWL_ASSETS_IMPORT_MAX_MB` MB and `GWL_ASSETS_IMPORT_MAX_ROWS` rows. The template has
the sheet to fill in, an **Allowed values** sheet (types, statuses, manufacturers, models, the districts of your region,
and for Assets the departments) and an **Instructions** sheet. Only the FIRST sheet is read. Row 2 is an example whose
name starts `EXAMPLE - `: it is skipped (the preview says how many were ignored). Formulas (`=...`) are refused. Identifier
columns are text in the template; a number cell in a serial / IMEI / MAC / phone-number column is reported (a warning, or
an error when Excel has already rounded it).

### Template columns (required marked *)

- **Assets:** Asset Name*, Asset Type*, Manufacturer*, Model*, Screen Size (inches) (monitors only), Serial Number*, Asset
  Tag, Department*, Location*, Actual Location, Status, Status Reason (when Damaged), Assigned To (Staff ID), General Use,
  Purchase Date, Warranty Expires. The upload does not connect monitors to computers.
- **Phones:** Asset Name*, Device Type*, Manufacturer*, Model*, Serial Number, IMEI, Status, Status Reason, Assigned To
  (Staff ID), General Use, Location, Actual Location (POS Terminal only), User Phone Number, Device Phone Number, Purchase
  Date. A Phone (type Ph) needs a
  serial number OR an IMEI (the phone form's rule, `AssetRecordService::phoneIdentityMissing`); a POS terminal or SIM card
  needs neither and may leave Manufacturer / Model blank. Serial and IMEI must not repeat in the file or the database.
- **Network:** Asset Name*, Device Type*, Manufacturer, Model (give both or neither), Serial Number, MAC Address, IP Address,
  SSID, Device Username, Location, Actual Location, Phone Number (MiFi only), Status, Status Reason. IP must be valid (and inside the location's
  ranges where there are any); the MAC needs 12 hex digits and is stored as `AA:BB:CC:DD:EE:FF`; serial and MAC must not
  repeat. Passwords are never imported.

A value in a column that belongs to another type (Actual Location on a Phone, Phone Number on a Router) is a row error.
Files made before these two columns existed still import.

### Rules shared by all three

Manufacturer, model and district must already exist (never created). The holder is found by staff ID among the people the
importer may pick in the form (a regional ICT user: their own region), must be active, and is never created. A blank
Location takes the holder's district when it is in the importer's region (a warning if not); a Location typed in the file
always wins and must be in the region. The preview lists every row's result, the first 200 issues, and a **Download issue
list** (row, column, severity, message, rebuilt from the stored file). "Import valid rows only" skips rows with errors;
without it nothing is imported while any row has an error. After a run the result card shows created / skipped / failed and
links back to the list.

## Racks (network cabinets / server racks)

**Assets > Racks** (`assets.racks`, `assets.racks.create|edit|show`, export `assets.racks.export.excel|pdf`). A rack is its
own record (`ict_racks`), **not** an asset type: devices point at it with `ict_assets.rack_id`, `rack_unit` (the starting
U, **1 = the bottom of the rack**) and `rack_unit_span` (the height in U, default 1). A device covers
`rack_unit .. rack_unit + rack_unit_span - 1`.

- **Which devices carry a position:** `IctAsset::RACK_ASSET_TYPES` = `Server`, `RT` (Router), `SW` (Switch), tested with
  `IctAsset::supportsRack($category, $type)` (the twin of `supportsUps()`). Access points, MiFi, P2P radios and 4G routers hang
  on walls and masts or sit on a desk, so they take no rack space; add a key to the constant to change that. The Rack /
  Starting U / U height fields are on the Assets form (servers) and the Network form (routers, switches) only, through the
  `HandlesRackPlacement` trait and the `x-assets.rack-fields` component. They are optional; once a rack is chosen the starting U
  and the height are required.
- **The rules live in `AssetRecordService`** (every writer goes through it, so they hold for the forms, the audit
  corrections and anything programmatic): `normaliseRack()` clears the three fields for a type with no rack or with no rack
  chosen (so changing a server to a laptop never leaves a stale position), and `guardRackPlacement()` runs inside the save
  transaction with the rack row locked: the range must fit in the rack's `total_units`, overlap no other device in it (the
  error names the device in the way), the rack must be in the device's own region and not Decommissioned. Only a placement that
  CHANGES is judged, so an unrelated edit of a device already mounted is never blocked by the rack's later state. The placement
  rule itself is `RackService::placementProblem()`.
- **Racks are written only by `RackService`** (create / update / delete, `assets.manage_racks`, re-read `lockForUpdate`, one
  audit row each: `create_rack`, `update_rack`, `delete_rack`). A rack's name is unique company-wide ignoring case, its code
  is optional and unique (a blank is NULL). It cannot be made shorter than the highest device in it, cannot be
  Decommissioned while devices are mounted, and **a rack with devices is never deleted** (the refusal says how many).
- **Scope:** a rack carries `region_id` (stamped from the actor's own region when created) and a `district_id` of that
  region, and is scoped exactly like an asset: reading is `scopeAssetsForViewing()` (Head Office ICT and unscoped roles see
  every region), writing is `scopeAssetsForActor()` / `RackService::mayWrite()` (own region; another region's rack answers 404).
  The device forms offer only racks of the actor's own region (plus the one the device is already in).
- **Permissions:** `assets.view_racks` (list, detail, the sidebar entry, the Rack row on a device page) and
  `assets.manage_racks` (create, edit, delete), granted to `super_admin`, `ict_team` and `ict_manager`; `admin` holds only MDM
  in Assets. Export of the rack list reuses `assets.export_inventory`. A person without `assets.view_racks` is not shown the
  device-form fields, and `rackPayload()` takes the keys out of what they save, so a forged request cannot change a placement.
- **List:** search (name, code, location, notes), status and district filters (all in the URL), selectable columns
  (`AssetListColumns::RACKS`, Phase 8) and the same Excel / PDF export as the other lists (one audit row per download).
  The detail page shows the rack, used / free U, the free stretches and the mounted devices from the bottom up.
- **Not built (separate follow-ups):** a visual rack-elevation diagram, power / load, cable / port mapping, rack analytics
  on Summary, a Racks card on the Dashboard, racks in the physical audit flow.
