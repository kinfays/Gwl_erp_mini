# 22. Distribution module (Phase 1: Supply Input Volumes)

Module slug `distribution`, behind `GWL_DISTRIBUTION_MODULE_ENABLED` (default `false`, `true` in `phpunit.xml`).

Phase 1 covers only **Supply Input Volumes (SIV), recorded per district**:
- The Distribution Officer, based at a regional office, records every month the meter of **every district of their own region**.
- A District Manager can see what was supplied to **their own district** in any month, read-only.

| Field | Meaning |
| --- | --- |
| Initial Volume (m3) | The district's meter reading at the start of the month |
| Final Volume (m3) | The district's meter reading at the end of the month |
| Volume Supplied (month) | Final - Initial, **worked out, never typed** |

Each month's Initial is the same district's previous Final, because it is one continuous meter per district.

> **Rework (November 2026).** The first build keyed SIV to a standalone "supply point" (only "AMASAMAN SIV" was ever made). That concept is gone. The key is now the existing `districts` table. See section 9 for the migration.

## 1. Data

`dist_siv_readings` holds one month of one district:

| Column | What it holds |
| --- | --- |
| `district_id` | NOT NULL; BIGINT like `districts.id`; restrict on delete |
| `region_id` | Copied from the district |
| `period_month` | DATE, first day of the month |
| `initial_volume`, `final_volume`, `volume_supplied` | `decimal(15,3)`, m3 |
| `live_period` | The month while the row is live, NULL once voided |
| `lock_version` | Rises on every edit and void |
| `recorded_by_user_id`, `updated_by_user_id` | Who wrote it |
| `voided_at`, `voided_by_user_id`, `void_reason` | Set by a void |

- **One live row per district and month.** MySQL has no partial unique indexes, so `live_period` equals `period_month` while the row is live and becomes NULL when it is voided. The unique index `(district_id, live_period)` then allows one live row per district and month, and a void frees the month.
- **Storage format.** The `date` cast stores `Y-m-d 00:00:00` on SQLite, so equality tests on `period_month` use `whereDate()`.

**SIV districts.** SIV is recorded for every district EXCEPT:
- the Head Office district;
- a region's regional office district ("X Regional Office").

Both are recognised by name (`LIKE '%head office%'` / `'%regional office%'`), the way `TransportScope` recognises Head Office. The rule lives only in `DistributionScope::sivDistricts()`, and the rework migration uses the same rule.

## 2. Volumes

- Volumes are `decimal(15,3)` strings handled with **bcmath** (`bcsub`/`bcadd`, scale 3), never floats. `composer.json` requires `ext-bcmath`.
- `Services/Distribution/Volume` is the only place a typed volume is parsed and a stored one is formatted:
  - Parsing accepts `3,747,241.44`, `3747241.44` or `3 747 241.44`.
  - Parsing refuses negatives, misplaced commas, more than 12 integer digits, and more than 3 decimals. Extra decimals are refused, never rounded.
  - Display uses thousands separators and 2 decimals, half up.
- Example: October 2026 at Amasaman, 3,936,523.852 - 3,874,954.22 = **61,569.632**, shown as 61,569.63.

## 3. Rules (all in `Services/Distribution/SivService`, per district)

- **The calculation.** `volume_supplied` is worked out only by `SivService::supplied()` (`bcsub`, scale 3). There is no SQL twin. Screens, exports and totals read the stored value, and the live preview calls `supplied()` through `preview()`. The column is not mass-assignable.
- **Order.** Final must be >= Initial.
- **Per district.** All of these run per (district, month), so two districts have independent chains:
  - **One meter.** Initial is the district's previous Final and is read-only. A typed Initial is ignored, except on the district's very first reading, where it is required.
  - **No gaps.** A new month must be the month right after the district's latest live one, otherwise "Enter <Month YYYY> first".
    - A month that is already recorded is refused.
    - A month before the district's first reading is refused.
    - A month after the current month is refused. **The current month itself is allowed**, so the end-of-month reading can be entered on the last days.
  - **Edits.** Only the district's latest live month may be edited or voided.
    - An edit changes Final, and Initial only on a first reading.
    - A void needs a reason (at most 500 characters), keeps the row, frees the month and leaves the reason on the row.
    - Nothing is hard-deleted.
- **Concurrency.** `lock_version`: the edit and void forms send the version they opened, and a newer one raises `SivConflictException`. A same-month race is caught by the unique index and reported as "already recorded".
- **Every write:**
  1. The `distribution.record_siv` permission is checked in the service.
  2. The district (or reading) is resolved inside the actor's reach first, so out of reach answers 404 before any typed value is validated.
  3. Inside one transaction, the district and then the reading are re-read `lockForUpdate` inside the reach, and the write is authorised on that copy.
  4. The rule is applied.
  5. One `AuditLog::record` row is written.
  6. After the commit, `DistributionBooksVersion` of the district's region is bumped (so NRW reads the change). Nothing else is fired.
- **Audit rows** hold the reading id, `district_id`, the period (`Y-m`) and field names only: never a volume or a reason.
- **`monthTable()`** gives each district one state for the month, in three queries whatever the number of districts. The total adds only entered districts and is `null` when none is entered, never 0.

| State | When |
| --- | --- |
| `entered` | The district has a reading for the month |
| `open` | The month is the district's next month; Initial is filled in |
| `open_first` | The district has no reading yet; Initial is typed |
| `blocked` | A month is missing before it: "Enter <month> first" |
| `before_start` | The month is before the district's first reading |
| `future` | The month has not started yet |

- **`yearTable()`** is the twelve months of one district, with a total that is `null` when nothing is recorded.

## 4. Who reaches what (`Services/Distribution/DistributionScope`, the only place)

| Who | Reads | Writes (also needs `distribution.record_siv`) |
| --- | --- | --- |
| `super_admin` | Every SIV district (picks a region on the month view) | Any SIV district (each write names its district) |
| `distribution_officer` | Every SIV district of their OWN region (never Head Office, never the regional office) | Same districts |
| `district_manager` (without `distribution_officer`) | ONLY their own district (`employees.district_id`) | Never. Their own district answers 403 (read-only), a sibling 404, even if someone grants them `record_siv` |
| Any other regional holder of `distribution.view` (none by default; e.g. `regional_chief_manager` if given it on the roles screen) | Every SIV district of their region | Only with `record_siv` |
| Head Office staff with access | Nothing by default; every region's SIV districts read-only with `GWL_DISTRIBUTION_HEAD_OFFICE_READS_REGIONS=true` | Never (403) |
| No employee region (or a district manager with no district) | Nothing | Nothing |

- Head Office shares a region id with its staff, so the Head Office district is excluded by name, never by region.
- Out of reach answers **404**. This holds on the screens (including Livewire ids and the district switcher), the exports and the services.
- The browser sends only a district or reading id, re-resolved inside the actor's reach on every call.
- The Livewire trait `ScopesDistributionByActor` only wraps the scope.
- Someone holding both `distribution_officer` and `district_manager` gets the officer's reach.
- Both roles are in `RoleGrantPolicy::REGIONAL_ROLES`, so UAC refuses them to Head Office staff. No new role-to-location rule was needed.

## 5. Permissions and roles

- Permissions (module `distribution`): `distribution.view`, `distribution.record_siv`, `distribution.export`, `distribution.view_nrw` (non-revenue water, volumes only, section 12; officer, district manager, super_admin). `distribution.manage_supply_points` was removed by the rework migration.
- Grants:

| Role | Permissions | Module |
| --- | --- | --- |
| `distribution_officer` | All three | Yes |
| `super_admin` | All three | Yes |
| `district_manager` | `distribution.view` only | Yes |
| `regional_chief_manager` | Nothing by default | No |

- The grants are made by the migrations. `DistributionRolePermissionSeeder` repeats them for fresh installs, and `ModuleAccessSeeder` lists the module for `district_manager` so a reseed keeps it.
- Layered checks:
  - route `module:distribution` + `permission:`;
  - the controllers' flag and module check (plus the scope's 404);
  - Livewire `mount()` (flag + module + `distribution.view`, district resolved inside the reach);
  - the service's own checks.

## 6. Screens

- **Month view** (`distribution.home`, the default):
  - Pickers: year, month (the previous month by default), and region (super_admin; Head Office with the switch on).
  - A table of every SIV district the user reaches: District | Initial | Final | Volume Supplied | Status (Entered / Not entered).
  - A district whose turn it is gets inline entry: Initial filled in and read-only (or typed for a first reading), Final typed, and a live preview of Final - Initial. The server works it out again on save.
  - A district that cannot take the month says why ("Enter <month> first", "Records for this district start in …", "… has not started yet").
  - A district with no reading shows "Not yet recorded", never 0.
  - The footer row shows the region's total supplied for the month and "x of y districts entered".
  - Each district name opens its year view.
- **District year view** (`distribution.district`, `/distribution/districts/{id}?year=`):
  - The Excel-like sheet: Month | Initial | Final | Volume Supplied, then the year total and "n of 12 months recorded".
  - The district's next month is the entry row (or a "First reading" form when it has none).
  - The latest month has **Edit** and **Void** (with a reason).
  - An officer can switch district.
- **District Manager.** `distribution.home` sends them to their own district's year view. The month view, if they open it, shows that one row. They get no entry, edit, void, switcher or export.
- **Exports** (`distribution.export` AND `distribution.view`; shared `TitledReportExport` / `ReportSheet`, text stays text; volumes are number cells at 3 decimals; "Not yet recorded" is text, never 0):
  - Month export (`distribution.export.month?year=&month=[&region=]`): the month view of one region. One audit row `distribution.export_siv_month`: region id, period, district and entered counts.
  - Year export (`distribution.export.year`, `/distribution/export/districts/{id}?year=`): one district's year. One audit row `distribution.export_siv_year`: district id, year, row count.

## 7. Settings (`config/gwl.php`, `.env`)

| Env | Default | Meaning |
| --- | --- | --- |
| `GWL_DISTRIBUTION_MODULE_ENABLED` | `false` | When off, the routes do not register, and the module is gone from navigation and Home. The components refuse to mount (404). |
| `GWL_DISTRIBUTION_HEAD_OFFICE_READS_REGIONS` | `false` | `true` lets Head Office staff who hold Distribution access read every region's SIV districts. Head Office never writes either way. |

## 8. Demo data (local only)

```
php artisan db:seed --class=DistributionDemoSeeder
```

- It uses the Accra West region and five of its districts (each is created only if missing).
- Data, all written through `SivService`:
  - Amasaman: July to October 2026 from the officer's sheet (3,692,194.07 → 3,747,241.44 → 3,804,929.72 → 3,874,954.22 → 3,936,523.852).
  - Sowutuom: July and August 2026 (demo figures), so it shows "Enter September 2026 first".
  - The other districts: nothing.
- It refuses outside `local`/`testing`. A district that already has readings is left alone. It is not in `DatabaseSeeder`.

## 9. Migrations

- `2026_11_27_000004_create_distribution_tables` and `2026_11_27_000005_seed_distribution_access`: the first build (supply points).
- `2026_11_28_000001_rework_distribution_per_district`, every step guarded with `hasTable`/`hasColumn`:
  1. **Maps every supply point that has readings to ONE SIV district before changing anything.** It uses the supply point's own `district_id`, else the one district of its region whose name matches (lower case, punctuation dropped, a trailing "SIV" / "District" ignored, e.g. "AMASAMAN SIV" = "Amasaman District"). Head Office and regional office districts never qualify.
  2. **Stops if any mapping fails.** A supply point with no match, several matches, or two supply points landing on the same district and month **stops the migration with a list and changes nothing**. Set `dist_supply_points.district_id` for each, then run `php artisan migrate` again.
  3. **Moves the readings.** It writes each reading's `district_id` and `region_id`, makes `district_id` NOT NULL, and moves the unique key to `(district_id, live_period)` (plus an index on `(district_id, period_month)`). It then drops `supply_point_id` and `dist_supply_points`.
  4. **Changes the grants.** It removes `distribution.manage_supply_points` and its grants, and gives `district_manager` `distribution.view` and the module (`updateOrInsert`).
  5. **`down()`** restores the old structure and grants, not the data.
- Tested on a scratch MySQL 8.4 database: migrate, roll back, load old rows with one unmappable supply point (refused, nothing changed), map it, migrate again. On the development database, "AMASAMAN SIV" (Accra West, no district) maps to "Amasaman District".

## 10. Decisions and assumptions

- Regional office districts are not SIV districts: no row, no entry.
- Head Office is read-only, and by default sees no district. The env switch widens it to read-only on every region.
- A district manager is read-only whatever permissions they are given; the officer role wins when a person holds both.
- `regional_chief_manager` gets nothing by default. The scope already treats any regional holder of `distribution.view` as a region reader.
- The current month can be entered; only later months are "future". The month view opens on the previous month.
- Voided months are kept (with the reason) but not shown or exported. The audit log records the void.
- Out of scope, but the schema and services leave room for: consumption, billing, approvals and notifications. Non-revenue water was added on 29 Nov 2026 (section 12).

## 11. Tests

`tests/Feature/Distribution/` (plain PHPUnit, fixtures from `TransportTestCase` plus Amasaman and the Accra West Regional Office, clock fixed at 27 Nov 2026):
- `SivServiceTest`: calculation (61,569.632), parsing and display, per-district chains (two independent), gap / future / duplicate / before-start, edit and void on the latest month only, conflict, month table states and totals ("not entered" is not zero).
- `DistributionScopeTest`: officer reach (never Head Office or the regional office), 404 on another region everywhere, district manager own district only and never writes (service), Head Office default and switch, no region, super_admin, officer + manager.
- `DistributionPermissionsTest`: grants, regional roles, routes, read-only regional viewer, sidebar and Home.
- `DistributionAuditAndExportTest`: audit contents; the month export is the officer's region only with "Not yet recorded"; the year export is one district, scoped and gated.
- `DistributionScreensTest`: month view entry and total, "Enter … first", first reading, year view edit and void, district switch (404 outside), district manager one row and no controls, super_admin region pick.
- `DistributionFeatureFlagTest`: defaults, flag off (routes rebuilt at boot), demo seeder.
- `DistributionReworkMigrationTest`: backfill by name and by district id, an unmappable and a regional-office supply point reported with nothing changed, a district-month collision.
- NRW: `tests/Feature/Commercial/NrwCalculationTest` and `NrwAccessTest` (Distribution reach, volumes only, the export, the books version, both flags).

## 12. Non-revenue water (NRW, added 29 Nov 2026)

Worked out ONLY by `Services/Commercial/NrwService` (docs/23-module-commercial.md section 13 holds every definition, the
statuses and their order). Distribution's part:

- **`Services/Distribution/SupplyReader`** is the ONLY way another module reaches SIV (read-only). For a set of districts and
  months it returns `district_id`, month, `initial`, `final`, the STORED `volume_supplied`, `previous_final` (the Final of the
  district's previous live reading, null for a first month) and the SIV status, `entered` or `not_entered` (live readings
  only; a voided month is not entered). Every pair asked for comes back, so a missing month is said, never 0.
  - `forViewer($user, ...)` narrows the districts with `DistributionScope::districts($user)`; `forDistricts(...)` with
    `DistributionScope::sivDistricts()` only, for a caller that has already scoped them with its own module's scope (the
    Commercial screen, through `CommercialScope`). NRW never recomputes Final - Initial: `SivService::supplied()` stays the
    one calculation of the volume.
  - SIV has no stored status column: the month view's states (`entered`, `open`, `open_first`, `blocked`, `before_start`,
    `future`) collapse on screen to "Entered / Not entered"; the reader exposes those two.
- **`DistributionBooksVersion`** (new, the twin of `CommercialBooksVersion`): a counter per region bumped by `SivService` after
  every record, edit and void commits. The NRW cache key carries it, so a SIV change shows in NRW the next time it is read.
- **Distribution > Non-revenue water** (`distribution.nrw`, `/distribution/nrw?month=&region=`, `distribution.view_nrw`):
  supplied, billed (all customers) and NRW in m3, NRW %, billed per 100 supplied, the status and the 12-month trend (region or
  a district, optional 3-month rolling line), indicative. **Volumes only**: the payload built for this view has no money
  (no billed rate, no value of water lost), no estimated share, no customers, no balances and no collection (the keys are
  removed by `NrwService`, not blanked), so neither the screen nor the export can show them. Reach is `DistributionScope`
  (the officer's region; a district manager's own district; Head Office nothing by default; super_admin picks a region; a
  district picked for the trend is re-resolved inside it: 404 outside). A district name opens its year view.
- **Export** (`distribution.export.nrw`, `/distribution/export/nrw?month=&region=`, Excel): `distribution.export` AND
  `distribution.view_nrw`; the shared NRW layout `CommercialExportService::nrw()` (it prints only the keys the payload
  carries); cap `gwl.nrw_export_max_rows`; one audit row `distribution.export_nrw` (region id, period, counts).
- **Permission** `distribution.view_nrw`: `distribution_officer`, `district_manager`, `super_admin` (migration
  `2026_11_29_000002_seed_nrw_permissions`, mirrored in `PermissionSeeder` and `DistributionRolePermissionSeeder`).
- **Both flags.** No NRW route, sidebar entry or export exists unless `GWL_DISTRIBUTION_MODULE_ENABLED` AND
  `GWL_COMMERCIAL_MODULE_ENABLED` are on; a component mounted anyway says the Commercial module is off and shows nothing else.
- There is no NRW target.
