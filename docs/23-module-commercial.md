# 23. Commercial module (monthly KPIs from the Detailed Billing Report)

Module slug `commercial`, behind `GWL_COMMERCIAL_MODULE_ENABLED` (default `false`, `true` in `phpunit.xml`).

The old Commercial module was removed by `2026_11_26_000001_remove_commercial_module` (its data is gone and is not restored).
This module is a rebuild **from zero**, on NEW tables prefixed `com_` (the old `commercial_*` names are never reused).

**Purpose.** A monthly KPI and performance analysis built from the billing system's "Detailed Billing Report" (xlsx), which
each regional office uploads once a month. The headline is **Sales, Billing and Collection**: actual, target and efficiency,
per district, then per route, then rankings and trends, plus who owes (and for how long) and how the customer base grows.

## 1. Definitions (each written ONCE, in one place)

| Term | Meaning | Where |
| --- | --- | --- |
| Groups | **The module is between PRIVATE and Government (MDAs) only** (`CategoryGroups::countedSegments()`), as the company's "Revenue Summary Report By Category - With Grouping" groups the service categories (section 1.1). **All** is never stored: it is **Private + Government** (the same as the Total used by targets). Screens open on Private; the switch offers **Private / Government (MDAs) / All**, with a "What is in ...?" note listing the categories of the chosen group; an old `?segment=others` link quietly becomes Private. The group whose key is `mda` is labelled "Government (MDAs)" in the switch and "Government" in narrow table headings (`Vocabulary::SEGMENTS` / `SHORT_LABELS`). | `CategoryGroups` (the ONLY mapping; it alone reads `com_category_groups`) |
| Not counted | The stored group `others` means **"Not counted"** (the mapping screen never says "Others"): a category mapped there, a code that is not in the table and a blank category are **kept** in the data and in the file's reconciliation, and **excluded from every read**: no screen, count, chart, export, ranking, NRW figure, debtor list or growth figure. Facts through `Vocabulary::applySegment()` (All = `whereIn(segment, countedSegments())`), customer rows through `CategoryGroups::applyCounted()` (applied by `CommercialScope::customers()`, so every customer read) and `applyToCustomers()`, split-by-group figures through `CommercialKpiService::pick()`. The uploader is told which category codes of the file are not counted, with their customer count and never an amount (a warning, never a block). A category moved from Not counted to Private or Government takes effect through `commercial:rebuild-facts` (queued by the mapping screen). | `CategoryGroups::countedSegments()`, `applyCounted()`, `BillingUploadService::notCountedSentence()` |
| Unmapped category | A code that is not in `com_category_groups`, or a blank category: Not counted, shown as "Unknown (777)" / "Unknown", named in the uploader's not-counted warning ("not in the category groups") and in a notice on the Overview for super_admin. A code in the table that nobody has assigned yet (`confirmed` false) is Not counted too. | `CategoryGroups::isMapped()`, `unmappedIn()` |
| Sales | The water billed in m3, the `Consume` column (the report's "Volume Total", actual + average). Every screen, tooltip, export and PDF calls it **Sales (m3)** (never "volume"; internal field names unchanged; the NRW screen keeps "Supplied" and "Billed (m3)"). | `BillingUploadService` (stored), `FactReader` (summed) |
| Billing | `Month Total` (the report's "Billing For Period") | same |
| Collection | **Total Payments** = `Paid This Month` + `Prev Month Payment` + `Offset Payment` (the report's "Total Payments"; its Collection Ratio is Total Payments / Billing For Period). The first build used Paid This Month only. | `CommercialKpiService::totalPayments()` and its SQL twin `totalPaymentsSql()` (the ONE definition) |
| Revenue adjustment | The `Adjusted` column (kept in the facts) | `BillingUploadService` |
| Closing balance | The net `Balance Due` (credits included), kept in the facts beside Total Arrears. Info tooltip wherever it heads a total: `Vocabulary::CLOSING_BALANCE_INFO` ("Sum of every account's Balance Due in the Detailed Billing Report, credits included. ..."). | same |
| Billed account | Month Total above zero | `BillingUploadService::addFigures()` |
| Total Arrears | Balances above zero only. A negative balance is a customer credit and is **never netted**, so Total Arrears can be higher than the closing balance. Shown as **"Total Arrears"** wherever it is a total (`Vocabulary::TOTAL_ARREARS`, with the info tooltip `TOTAL_ARREARS_INFO`); a count of such accounts is "accounts in arrears". Only a per-account column keeps "Owed (GH¢)" (the Debtors and Customer growth lists). Internal keys (`owed`, `owed_balance`, `owing_accounts`) are unchanged. Renamed from "Owed" on 3 Dec 2026. | `CommercialKpiService::totalArrearsSql()` (customer rows), the facts' `owed`, `ArrearsAgeService` |
| Meter status | `W` working, `F` faulty, `N` no meter, `U` / blank / anything else unknown | `Vocabulary::meterStatus()` |
| Bill status | `REGULAR`, `UNBILLED`, and two different estimates, kept apart (stored as they are since 1 Dec 2026): **`ESTIMATED` = "Estimate (System Generated)"**: a working meter the reader could not get to, billed from the average of the customer's previous consumption; **`ESTIMATE` = "Estimate (No meter or Faulty Meter)"**: no meter or a faulty one, billed on the number of people using water in the house. Both together are **"billed on an estimate"** (the share used by NRW, "Things to look at" and the Dashboard, same maths as before). The bill status is the definition; the meter status never decides. | `Vocabulary::ESTIMATES` (values, labels, the two-sentence explanations shown as info tooltips), `billStatus()`, `isEstimated()`, `isEstimateSystem()`, `isEstimateNoMeter()` |
| Account status | The billing system's codes: `ACTB` active billing, `ACTN` active non-billing, `DISC` disconnected, `DISN` disconnected non-pay, `DISO` disconnected others, `CNTL` control account, `HOLD` holding billing actions, `NFLO` no flow, `SUSP` suspended, `TRFR` transferred, `VACN` vacant account (shown as "Active, billing (ACTB)") | `Vocabulary::ACCOUNT_STATUSES`, `statusLabel()` |
| Disconnected | Status **`DISC` or `DISN`** only (`DISO`, `SUSP`, `VACN`, `HOLD`, `NFLO`, `TRFR`, `CNTL` and a blank status are not). The ONE list: the upload stores `is_disconnected` from it; Customer growth and the Debtors' "disconnected and still owing" both read that flag. | `Vocabulary::DISCONNECTED_STATUSES`, `isDisconnected()` |
| Category names | Shown as "Domestic Metered (611)", from `com_category_groups`; an unmapped code "Unknown (777)" | `CategoryGroups::label()` (`Vocabulary::categoryLabel()` forwards to it) |
| "None" dates | `1900-01-01` and `2000-01-01` (stored as NULL) | `Vocabulary::isSentinelDate()` |
| Monthly target | ONE value per district, group (Private, Government) and KPI for a year, typed by the RCOM: it is the target of **every month** of that year (section 2.2). Nothing is divided by 12. Blank = no target. | `TargetService` (the only writer), `CommercialKpiService::monthTarget()` / `segmentTarget()` |
| Total target | Private + Government, only when **both** exist (never a partial sum; the screen says which one is missing). Computed, never typed, never stored. | `CommercialKpiService::totalTarget()`, `missingTargets()` |
| Year's target | The monthly value x 12 (per group and Total, same blank rules) | `CommercialKpiService::yearTarget()` |
| Efficiency | Actual / that month's target x 100: Private and Government each on their own actual, Total = (Private actual + Government actual) / Total target; on All (= Private + Government) the actual and the measured actual are the same. `null` on a missing or zero target (blank, never 0, never carried over from another year). Green from 100 %, amber from 85 %, red below. | `CommercialKpiService::efficiency()` |
| Year to date | The actuals of the months of the year with a live upload, against the monthly value x the number of those months (a month never uploaded does not count against the district). "Of the year's target" = the year-to-date actual / (value x 12). Both blank without a target. | `CommercialKpiService` |
| Region target | Sum of its districts' monthly values (per group and for Total), blank unless every district with figures that year has one | `CommercialKpiService::regionTarget()` |
| Collection ratio | Collection (Total Payments) / billing ("GH¢ 103 collected for every GH¢ 100 billed"); `null` on zero billing, shown as "-" (never "#Error" or 0) | `CommercialKpiService` |

### 1.1 The category groups (`com_category_groups`, confirmed by the Commercial team from the Accra West report)

| Group | Codes |
| --- | --- |
| PRIVATE | 601 Bulk Water Sales, 605 Tanker Service, 609 Non Residential, 610 Commercial Water Sale, 611 Domestic Metered, 612 Commercial, 613 Industrial, 614 Private Institution, 615 Sachet Water, 618 Industrial Sewer, 627 Post & Telcom, 630 Bottled Water and Drinks, 631 Intra Comp Sales, 635 Tanker Owners, 643 Metered Standpipes |
| MDAs | 620 Security Services, 621 Ministries\Departments\Agencies, 622 Metropolitan\Municipal\District Assemblies, 623 1st Cycle Institution, 624 2nd Cycle Institution, 629 3rd Cycle Institution |
| Not counted (stored `others`) | 651 Reconnection Fee, 652 New Service Connection Fee, 654 Transport Charges, 662 Rental From G. House, 672 Transport Hire, 674 Other Revenue, 999 Unknown, and every unmapped or blank category |
| Not counted, not yet assigned (`confirmed` false) | 602 Bulk Supply Free Zones, 616 Domestic Sewer, 617 Commercial Sewer, 619 Institution Sewer, 625 Municipal Sewer, 626 Government Sewer, 628 Broadcasting, 632 Ports and Harbours, 633 Bottled Water and Drinks Sewer, 641 Standpipes, 642 Hand Pumps, 653 Meter Rent Charges |

**Checked on 1 Dec 2026** (local data, the four live Accra West months June to September 2026): the Not counted categories hold
no volume and no billing (a few dozen customers a month in fee and charge codes such as 651 and 999), so leaving them out of
NRW changes no volume.

- Seeded by migration `2026_11_28_000005_group_commercial_categories_and_total_payments` and mirrored by
  `CommercialCategoryGroupSeeder` (which only adds a missing code, so it never undoes a regrouping).
- **Never hard-code a category code, a list of codes or a list of groups** outside `CategoryGroups` (tests excepted). A
  segment filter on customer rows is `CategoryGroups::applyToCustomers()` (a sub-query on the table: Private / MDAs = its
  codes, All = the codes of the counted groups); every customer read starts from `CommercialScope::customers()`, which applies
  `applyCounted()`. Facts carry their group in `segment`, written from `CategoryGroups` when the facts are built, and are read
  through `Vocabulary::applySegment()` (All = the counted groups).
- **Only `super_admin` edits the mapping** (Commercial > Settings > Category groups, `commercial.categories`): code, name,
  group (Private, MDAs or **Not counted**), confirmed; a new code can be added; nothing is deleted. `CategoryGroups::save()` audits one `commercial.category_group`
  row per changed code (the code, the group before and after, and the NAMES of the fields that changed: never a category
  name), bumps the books version of every region, and queues `RebuildCommercialFacts` (a queue worker is needed): until it
  has run, the KPI screens still show the old grouping while the customer lists already show the new one.

Money is integer **pesewas** (`Services/Commercial/Money` is the only converter); volumes are `decimal(15,3)` strings handled
with bcmath (`Volume`, `Decimal`), never floats. A spreadsheet number arrives as a PHP float and is read back as its decimal text.

## 2. Data

| Table | One row per | Notes |
| --- | --- | --- |
| `com_uploads` | uploaded file (ONE month of ONE region) | `collection_partial` = the month's collection lacks prior-month and offset payments (read before they were kept, or the file has no such column; shown on screen and in exports). `estimates_split` = the month's rows keep `ESTIMATE` and `ESTIMATED` apart (true for a month read from 1 Dec 2026; false before, when both were stored as `ESTIMATED`). Status `queued` -> `processing` -> `pending` (checked) / `failed` -> `live` -> `voided` (replaced or withdrawn); `discarded`. `live_period` = `period_month` while live, NULL otherwise; unique `(region_id, live_period)` (MySQL has no partial index). `file_hash` (sha256) warns on an identical re-upload. `checks` (blockers, warnings) and `preview` (district totals) are JSON. |
| `com_category_groups` | service category code (string key) | name, `segment` (private / mda / others), sort order (the report's order), `confirmed` |
| `com_customer_months` | upload x account | district, route code, account no, account name, meter no, category (its group is looked up, never stored), account status, `is_disconnected` (from `Vocabulary::DISCONNECTED_STATUSES`; worked out again from the stored status by the 1 Dec 2026 migration, so `DISO` is no longer flagged), meter status, bill status (`ESTIMATE` / `ESTIMATED` apart since 1 Dec 2026), readings, consume, water charge, month total, previous balance, paid this month, prev month payment, offset payment (both NULL on rows read before 28 Nov 2026), adjusted, balance due, last read and pay dates. Indexes `(upload_id, district_id, account_no)`, `(account_no)`, `(upload_id, district_id, route_code)`. No phone or e-mail (the file has none). |
| `com_route_facts` | upload x district x route x segment (private / mda / others = Not counted, kept but never read) | accounts, billed accounts, volume (sales), water charge, billing, collection (Total Payments) and its parts paid / prev month / offset, adjusted, closing balance (`balance_due`), owed, credit, owing accounts, unbilled / estimated (both estimates) / estimated-on-a-faulty-meter / faulty-or-no-meter / disconnected counts; since 1 Dec 2026 `unbilled_billing`, `estimated_billing` (both estimates) and the split `estimate_no_meter_count` / `_billing`, `estimate_system_count` / `_billing` (NULL for a month that cannot be split) |
| `com_category_facts` | upload x district x category code, with its `segment` | the same figures (the district KPIs and the category breakdown are summed from here) |
| `com_meter_facts` | upload x district x segment x meter status | accounts, estimated, billing, collection (meter health) |
| `com_district_monthly_targets` | district x group (`private` / `mda`) x KPI (`sales` / `billing` / `collection`) x year | ONE monthly value: `monthly_m3` decimal(15,3) for sales, `monthly_pesewas` bigint for billing and collection (a row holds only its KPI's column); `region_id`, `created_by_user_id`, `updated_by_user_id`. Unique `(district_id, segment, kpi, year)`. A blank target is NO row. |
| `com_targets` | district x year | **The old yearly targets: left untouched and NEVER read** (section 2.2). To be dropped by a later cleanup migration. |

- Facts and customer rows are written ONLY by `BillingUploadService` (bulk inserts); the model hook
  (`ImmutableCommercialRow`) refuses Eloquent updates and deletes. Only the service's purges and the prune remove rows.
- An account is identified by its **account number across months**: its route or district may change; history follows it.
- A **route is ALWAYS district + 4-digit code** (`AMASAMAN 4601`): 39 codes are reused by different districts in the real
  file, and each is a different route. Every table, query, screen and export keys routes by `district_id` + `route_code`.
- Periods are stored the way Eloquent's `date` cast writes them (`Services/Commercial/Period::db()`), so plain-query inserts
  and model writes agree on SQLite (`Y-m-d 00:00:00`) and MySQL (DATE); compare with `whereDate()`.
- All ids are BIGINT (`foreignId()` matches `regions`, `districts`, `users`). Checked on MySQL 8.4: migrate, roll back, migrate.

### 2.1 Rebuilding the facts (`php artisan commercial:rebuild-facts [--upload=ID] [--region=ID]`)

`BillingUploadService::rebuildFacts()` (also queued after every change of the groups) works out the route, category and
meter facts of every LIVE upload again from its customer rows, with the same `accumulate()` the upload uses, inside one
transaction per upload with the upload locked. The totals must equal the upload's stored totals (customers, volume, billing,
Paid This Month); a difference aborts THAT upload, leaves its facts as they were and says which figure. Voided uploads are
skipped, and so is a live upload whose customer rows were removed by the retention (its facts keep the split they had).
Idempotent; one `commercial.rebuild_facts` audit row of ids and counts; the command prints ids, months and counts only.
**Run it once after `php artisan migrate`** (after the 1 Dec 2026 migration it fills `unbilled_billing` and `estimated_billing`
for every live month, the estimate split for the months read since, and the disconnected counts from the corrected flag). A
month read before 1 Dec 2026 stored `ESTIMATED` for both estimates: the rebuild never guesses, so its split stays blank ("not
split, upload the month again") while "billed on an estimate" is complete. Old customer rows have no Prev Month Payment / Offset Payment, so a rebuilt old
month is marked `collection_partial` ("collection excludes prior-month and offset payments") until it is uploaded again:
re-upload the months already published to get the full Total Payments.

### 2.2 Monthly targets (`TargetService`, the only writer; added 29 Nov 2026)

- The RCOM enters **one monthly value per district, per KPI, per group (Private, Government (MDAs)), for a year**, and that
  single value is the target of every month of the year (for example a Sales target of 12,345.67 m3 a month for 2026: each of the
  12 months is measured against 12,345.67). Total = Private + Government and the year's target (x 12) are worked out by
  `CommercialKpiService`, never typed or stored.
- **The old yearly targets were not converted.** They were entered as Private + Government combined and cannot be split, so
  carrying them over would give wrong efficiencies. `com_targets` is left untouched and unread (a test scans `app/` and the
  views for it); the new table starts empty and every view says "Targets for 2026 have not been set yet" until the RCOM
  enters the real monthly figures. A later cleanup migration drops `com_targets`.
- **Writing** needs `commercial.manage_targets` AND the regional-office reach: the RCOM for the districts of their OWN region,
  `super_admin` any region (`CommercialScope::authorizeRegionWrite()`: 404 for another region, 403 for read-only staff). A
  district id outside the actor's reach (another region, Head Office, the regional office) is a **404**, decided before
  anything typed is validated, and the districts are re-read inside the actor's scope (`lockForUpdate`) in the transaction.
- Input accepts thousands separators (`,` or a space between groups of three: `12,345.67`, `12 345.67`), up to 2 decimals for
  money and 3 for sales (`Decimal::typed()`, used by `Money::fromTyped()` / `Volume::fromTyped()`). **Blank = no target** (no
  row, never 0; clearing a value deletes its row). **Zero and negative are refused**, as are misplaced separators, words and
  extra decimals. Nothing is saved when one value is wrong.
- **One audit row per save** (`commercial.set_targets`): region, year, and per group and KPI the NUMBER of cells changed and
  cleared, never a value. The books version of the region is bumped after every save that changed something.
- **Editing the value of a year that already has uploads is allowed** and immediately changes the efficiency of every month
  of that year, past months included (one value is run against each month). The screen says so next to Save.

## 3. Who reaches what (`Services/Commercial/CommercialScope`, the only place)

Reach follows **where the person is based** (`employees.district_id`). "Commercial districts" are the districts of a region
except the Head Office district and the region's regional office district (both recognised by name, in `CommercialScope` only).

| Who | Reads | Uploads / sets targets |
| --- | --- | --- |
| `super_admin` | every region (picks one on screen) | picks the region to upload for / set targets of |
| Based at a regional office (RCOM, a regional-office Commercial Officer, any other holder of `commercial.view` there) | every commercial district of their region | upload with `commercial.upload`; targets with `commercial.manage_targets` (RCOM) |
| Based at a normal district (a district-based Commercial Officer) | their own district only | never (403) |
| `district_manager` (without a Commercial role) | their own district only, always | never: 403 on their own region, 404 on a sibling |
| Head Office staff | nothing by default; every region read-only with `GWL_COMMERCIAL_HEAD_OFFICE_READS_REGIONS=true` | never |
| No employee record / region / district | nothing | never |

- Head Office shares a region id with its staff, so it is recognised by `location_type` and by name, never by region alone.
- Out of reach answers **404** (Livewire ids, the district switcher, exports, services), resolved before anything typed is
  validated. The browser only ever sends ids, re-resolved inside the reach.
- **Customer rows** use exactly the same reach (`CommercialScope::customers()`) AND need `commercial.view_customers`: a
  district user cannot reach another district's customer by id, account number or name (the search finds nothing, an account
  link is a 404).
- **The one deliberate exception is the rankings**: `CommercialScope::peerDistricts()` gives the commercial districts of the
  viewer's own region, and ONLY `RankingService::rankingPeers()` uses it, returning name, actual, target, efficiency and rank
  of the three KPIs (one group: Private, Government or Total; one month) plus whether the row is the viewer's own district. Never routes, balances,
  categories, customers or anything else.
- The Livewire trait `ScopesCommercialByActor` only wraps the scope (a separate trait, as for every module).
- Upload needs `commercial.upload` AND the regional-office test (`writesForRegion()`); a hidden button is only a courtesy.

## 4. Roles and permissions

Permissions (module `commercial`): `commercial.view`, `commercial.view_customers` (account names, numbers and balances),
`commercial.upload`, `commercial.manage_targets`, `commercial.export`, and `commercial.view_nrw` (non-revenue water, read-only,
all four roles below; section 13).

| Role | Permissions | Where it may be given (`RoleGrantPolicy`) |
| --- | --- | --- |
| `regional_commercial_manager` (RCOM, "Regional Commercial Manager") | all five | `REGIONAL_OFFICE_ROLES`: staff based at a regional office only |
| `commercial_officer` ("Commercial Officer") | view, view_customers, upload, export | `REGIONAL_ROLES`: a regional office or a district (never Head Office) |
| `district_manager` | view, view_customers | (already regional) |
| `super_admin` | all five | |

Both new roles are ICT-assignable, not protected, not system roles. Grants are made by migration
`2026_11_28_000003_seed_commercial_access` and mirrored by `CommercialRolePermissionSeeder`; `ModuleAccessSeeder` lists the
module for the two roles and `district_manager` and keeps it out of the HR roles. The Commercial Officer exports (Commercial
team's decision; added by `2026_11_28_000004_grant_commercial_export_to_officer`), but only what they reach: the region at
the regional office, their own district at a district.

Layered checks: route `module:commercial` + `permission:`; the controllers' flag + module check; Livewire `mount()` (flag,
module, permission, reach); the services' own checks.

## 5. The upload (`BillingUploadService`, every rule in `analyze()`)

**File format** (verified from the real July to November 2026 Accra West files: tens of thousands of customers, a few hundred
routes, about 14 MB a month): two sheets, a **"Document map" FIRST** (route links only) and the data sheet `rptBillingDetails_ExP`; a filter cell `BILL PERIOD: July-2026 - July-2026` / `REGION: ACCRA WEST` (two lines in one cell);
then per route a group row (`AMASAMAN 4601`), a header row starting `Account #`, the customer rows, and a subtotal row whose
text reads `Customer Count: 1,234`.

1. **Stage** (`CommercialUploadController` -> `stage()`): a plain multipart POST (a Livewire temporary upload is capped at
   12 MB); permission + regional-office reach; super_admin names the region, anyone else always uploads for their own;
   `.xlsx` with a zip signature; `gwl.commercial_upload_max_mb`; stored on the private `local` disk as
   `com-uploads/<random>.xlsx`; sha256 kept; audit `commercial.upload`; the job `ProcessBillingUpload` is queued.
2. **Analyze** (the job, one try, 30 min timeout): `BillingFileReader` streams the data sheet (named `rptBillingDetails_ExP`, else the first sheet that
   is not the "Document map") with OpenSpout's read-only reader (never 67k x 37 cells in memory) and reports formula cells. The rules:
   - columns are found by **header name** (spacer and merged columns tolerated: a value is taken from its header's column or
     the next filled cell before the next header); missing required columns block the file;
   - the filter cell: **one month only** (start = end, else "export each month on its own"), **not in the future**, and the
     **region must be the uploader's** (matched by name through `DistrictResolver::region()`);
   - each group row's district is matched by `DistrictResolver` (below); an unmatched name blocks, never guessed;
   - **reconciliation**: every route's subtotal (customer count, thousands comma allowed; consume, month total, paid, balance
     due) must equal the sum of its rows (tolerance 0.01, exact decimals); Month Total = the sum of its charge columns per
     row; account numbers unique in the file; account number and name required (12 digits usually, one is 13: no length is
     assumed); a formula cell is refused; `gwl.commercial_upload_max_rows`;
   - the reconciliation reads **every** row (the subtotals include every customer, Not counted ones too); only the analysis
     leaves the Not counted categories out. The uploader is told which category codes of the file are not counted, with
     their customer count (never an amount): a warning, never a block, so a new Private category cannot disappear unnoticed;
   - a total row outside a route (a district or grand total) that does not match is a warning, not a blocker;
   - customer rows are inserted in chunks of 1,000 while the file still adds up; the facts are written once at the end;
   - a blocked file keeps NO rows and lists its problems (route, field, sheet row, file value, worked-out value). Problems,
     logs and audit rows never hold an account name or number.
   - progress (`rows_read`, a note) is written every 2,000 rows; the Uploads screen polls it. The staged file is deleted
     when the reading ends (or by the prune after `gwl.commercial_staged_file_hours`).
3. **Publish**: one transaction, the upload re-read `lockForUpdate`; any live upload of the same region and month is voided
   (`void_reason = replaced`, `replaced_by_upload_id`, its facts KEPT, its customer rows purged in the same transaction);
   the new one becomes live. A same-moment race hits the unique key and is reported. Audit `commercial.publish_upload` and
   `commercial.void_upload` (ids, period, counts).
4. **Withdraw** a live month (reason required) and **discard** a checked one; nothing is ever deleted from `com_uploads`.
5. `CommercialBooksVersion` (per region) is bumped after every publish, void and target save; every cached payload carries
   it in its key.

**`DistrictResolver`** (the only place file names meet ERP names), among the commercial districts of the upload's region:
the alias list `GWL_COMMERCIAL_DISTRICT_ALIASES` ("FILE NAME=ERP name;..."), then the normalised name (upper case,
punctuation and slashes as spaces, a trailing "District" dropped: `DARKUMAN/GBAWE` = "Darkuman/ Gbawe District"), then one
part of a slashed ERP name (`KANESHIE` = "Kaneshie/ Awudome District"). Exactly one match is required.

## 6. Screens (Livewire, thin; every number from a service)

- **Overview** (`commercial.home`; a second tab, **Dashboard**, is section 14): month picker (latest uploaded month by default), Private / Government (MDAs) / All;
  three cards (Sales, Billing, Collection) with actual, the month's target (the year's monthly value), efficiency ring, the
  share of the year's target so far, and an arrow on the previous uploaded month. The cards follow the switch: Private and
  Government their own target, All (= Private + Government) the Total target and efficiency. "Districts at a glance"
  (collection efficiency and ratio); "Things to look at" (`InsightService`, built from the overview payloads only, including
  "Government (MDAs) owe GH¢ X and paid GH¢ Y this month", "Targets for 2026 have not been set yet" and "x% of a district's
  bills were billed on an estimate (either estimate)"); for super_admin, a notice of the categories that are not in a group
  (not counted).
- **Districts** (`commercial.districts`): for each KPI (Sales m3, Billing, Collection) a table with **Private | Government |
  Total** columns, a row per district and the region total, with a toggle **Actual | Target | Efficiency** above the three
  tables (`CommercialKpiService::groupGrid()`). Total is always Private + Government (a footnote says so).
  Then the collection ratio (Private | Government | Total) and the **category breakdown**. A district-confined user is
  redirected to their own district's page.
- **Category breakdown** (`CommercialKpiService::breakdown()` / the district payload), laid out like the company report:
  the PRIVATE and MDAs blocks, a row per category with customers (code and name), a block total and the total (Private +
  Government; the company report's REPORT TOTAL also holds the Not counted categories); columns customers, **Sales (m3)**,
  billing, collection, collection ratio ("-" on zero billing), **Total Arrears** and closing balance (both headings carry their info tooltip). On the Districts page it has a
  **District filter** in its header ("All districts" or one; URL `district`), only for people who read a whole region
  (regional office, Head Office reading regions, super_admin; `DashboardService::readsRegion()`): the district is resolved
  inside `CommercialScope` and the region on screen before anything else (another region's district, the regional office,
  Head Office, a non-number, or ANY pick by a district user = 404). It changes the breakdown (rows, block totals, total) and
  its own Excel / PDF (`commercial.export` `report=breakdown`), not the other tables; the description names what it covers. A
  district user sees only their own district's breakdown on the District page. Also in the district and overview exports.
- **District page** (`commercial.district`): month and year-to-date KPIs (target so far = value x months uploaded, the
  year's target, "of the year's target"), month-by-month charts (actual bars against the monthly target as a flat line: the
  target is the same every month; on All the actual is Private + Government),
  routes needing attention (lowest collection ratios, customers with no billing, collection far above billing = "check late
  payments"), and the routes table (search, sort, filter): sales, billing, collection, collection ratio, share of the
  district's billing, Total Arrears (with its tooltip). Routes have no efficiency. Then the category breakdown of the district (every group, whichever
  group is on screen).
- **Where you stand** (`commercial.rankings`): per KPI, a group selector **Private (default) | Government | Total**; ranking
  on that group's efficiency with a podium, the viewer's district highlighted, actual figures of that group for every peer
  (Private + Government for Total), ties sharing a rank, "You are 2nd of 5 on collection"; a district with no target for
  that group is shown by its actual only, with a note. Fed only by `rankingPeers()` (same columns, nothing else leaks).
- **Debtors and age of arrears** (`commercial.debtors`, needs `view_customers`): see section 7. It follows the switch. On the
  **Government (MDAs)** view it adds "Government (MDAs): who owes, by category" (`ArrearsAgeService::categorySummary()`: Total Arrears, accounts in arrears, "no
  payment in 90 days" count and amount, average days, months of bills owed per category 620/621/622/623/624/629), with links to
  the top 20 debtors and the MDAs' collection ratio over time (Trends on the MDAs view).
- **Customer growth** (`commercial.growth`, needs `view_customers`): see section 8 (follows the switch).
- **Trends and insights** (`commercial.trends`, `TrendService`). Needs at least 3 uploaded months and says so ("Upload more
  months to see trends").
  - **Headline table**: Figure | This month | **Efficiency** | **Against last month** | **Against same month last year** |
    Year to date | 3-month average before | Year-to-date efficiency (on the views with targets). There is no Direction column
    and no "Of the year's target" here. Each value is followed by an arrow (the module's `com-arrow` style, up green, down
    red, steady grey; within 2 % or 2 points = steady, `TrendService::arrow()`): This month = against the average of the
    three uploaded months before it (what Direction said); the comparisons = their own change; the 3-month average = against
    the average a month earlier; Efficiency = that month's efficiency (`CommercialKpiService::totalFor()`: Private,
    Government, the Total on All; blank, never 0, without a target) with an arrow against the previous uploaded month's
    efficiency in percentage points.
  - **Billing quality** table (it replaced the "Estimated bills" / "Estimated because the meter is faulty or missing"
    tiles): Not billed this month, **Estimate (System Generated)**, **Estimate (No meter or Faulty Meter)** (each with an
    info tooltip from `Vocabulary::ESTIMATES`) and "Billed on an estimate" (both): customers, share of customers, **Billed
    this month (GH¢)** (the Month Total of those accounts) and **% of value** (its share of the group's billing this month,
    one total for every row; `null` "-" on a zero total; worked out in `TrendService::quality()`). A month read before
    1 Dec 2026 shows the two estimates as "-" with "upload the month again to split them".
  - **Total Arrears (GH¢)** stays a tile beside it (it is about arrears, not billing).
  - **Meter health** table: customers, share, billed on an estimate, Billed this month (GH¢), % of value (same total),
    collection, collection ratio.
  - Charts: billing and collection, collection ratio, "Not billed and billed on an estimate (% of customers)", Total Arrears and
    credits; the category mix (counted categories only).
- **Uploads** (`commercial.uploads`, regional office only): upload form, progress, checks (with the not-counted warning),
  preview by district (every customer of the file, then Private and Government customers, sales, billing and collection,
  and the counted billing and collection), Publish
  (warns when it replaces a live month), Discard, history with who uploaded and who published, Withdraw.
- **Category groups** (`commercial.categories`, super_admin only): see section 1.1.
- **Monthly targets** (`commercial.targets`, everyone with `commercial.view`): "Monthly targets for 2026" with a year picker
  (and a region picker for super_admin). One row per district of the region on screen (a district user sees only their own
  district), three KPI column groups (Sales m3 a month, Billing GH¢ a month, Collection GH¢ a month), each with Private |
  Government (MDAs) | Total. Private and Government are inputs; Total is read-only, worked out live as you type (display
  only; the saved Total is `CommercialKpiService`'s) and shown muted with the year (x12) under it, or "Government target
  missing". A region total row (only when every district has a value). On phones one card per district (the same inputs).
  Collection is filled from Billing as you type (the two targets are usually the same) while it is empty or still equal to the
  Billing value it was filled with; once someone types a different collection figure it is left alone (browser only: both are
  saved as typed). "Copy last year's values" fills the inputs and saves nothing; thousands separators; inline field errors; an unsaved-changes
  warning (leaving the page, changing year or region); one "Save targets" button with "Changing a target changes the
  efficiency of every month of this year". Only the RCOM (own region) and super_admin get inputs and buttons; everyone else
  sees the values read-only, and `TargetService` refuses them anyway.
- **Exports** (`commercial.export`, `/commercial/export/{report}/{format}`): Excel and PDF of the overview, district page and
  rankings (shared `TitledReportExport` / `exports.report-pdf`), Excel of the debtors and new-customer lists (also need
  `view_customers`). The overview and district exports carry the monthly target, efficiency and a Private | Government (MDAs)
  | Total table per KPI; the district export also the year's target and the share of it; the rankings export follows the
  group (`?group=`); `report=breakdown` is the category breakdown on its own (region or one district); `report=growth_accounts`
  (Excel, `view_customers`) the disconnected / reconnected / not-in-this-file lists of Customer growth. Row caps `gwl.commercial_export_max_rows` / `_pdf_max_rows`; one audit row of counts per download.

## 7. Age of arrears (`ArrearsAgeService`, the only place)

- (a) **Days since last payment**, counted to the end of the bill month (a payment after it counts as 0). Bands: paid within
  30 days, 31-60, 61-90, 91-180, over 180, never (no Last Pay Date).
- (b) **Months of bills owed** = balance owed / the account's latest non-zero monthly bill (this month's, else its latest
  earlier uploaded month's); blank when never billed.
- (c) **Months in arrears** = consecutive uploaded months, back from this one, with a balance above zero; "needs more months"
  with one uploaded month; "N or more" when the run reaches the first uploaded month.
- A district's age = balance-weighted averages of (a) (never-paid accounts left out and shown in their own band) and (b),
  and the Total Arrears (and accounts in arrears) in each band. Credits are shown apart. The list's per-account column stays
  "Owed (GH¢)" (one account's balance owed).
- Lists: everyone who owes; top 20; stopped paying (paid in the previous uploaded month, nothing this month); disconnected
  and still owing; **1, 2, 3 month(s) in arrears and 4 months or more** (`ArrearsAgeService::LISTS` / `ARREARS_LISTS`, the one
  place for keys and labels). They filter by the column (c): `whereArrearsRun()` is its SQL twin (balance above zero this month
  and in each of the previous N-1 uploaded months; an exact list also needs the next earlier uploaded month NOT above zero;
  "4 or more" has no upper bound; an account missing from a month counts as not owing, like `arrearsRun()`). A run that reaches
  the first uploaded month shows as "N or more" and is listed under N. Screen, export, search, District filter and the
  Private / Government (MDAs) / All switch all use the same `listQuery()`. With fewer uploaded months than the list needs
  (`monthsNeeded()`: 2 for 1 month, else N) the screen says "Needs more uploaded months" and the export is empty. An unknown
  `?list=` falls back to everyone who owes (`normaliseList()`). The stat tiles and band table above the list describe everyone
  who owes and do not change with the list (as for Top 20). Search by account number or name (`%`/`_` are plain text), sort, page; one account's months on click.
  The definitions are printed on the screen.

## 8. Customer growth (`CustomerGrowthService`, the only place)

Customers are never removed from the database: a customer who stops is **disconnected** and may later be **reconnected**.
Both come from the account **Status** of `com_customer_months` (the stored `is_disconnected`, from the one list
`Vocabulary::DISCONNECTED_STATUSES` = `DISC`, `DISN`), never from an account being absent. ("Lost" and "came back" are gone.)

- **New** = an account number in this month's live upload that is in NO earlier live upload of the region, and nothing else
  (a new account that arrives already disconnected is only new).
- **Disconnected this month** = in the previous uploaded month with a status that was not disconnected, disconnected now.
- **Reconnected this month** = disconnected in the previous uploaded month, not disconnected now.
- **Disconnected accounts now** (the stock at the month) and their **Total Arrears** ("Disconnected, Total Arrears (GH¢)":
  balances above zero; a credit is never netted), per district and in total. **Net change** = new + reconnected - disconnected. The customer base counts accounts and
  billed accounts as before.
- **Data check, not a headline**: accounts of the previous month's file that are missing from this month's file give one
  quiet line ("N accounts of last month are not in this file; check the upload"), never a disconnection; their list is one
  of the lists below.
- The region's first upload is the **baseline** (no flow figure: "needs one more month", only the stock); when a month is
  missing in between, the next month's figures cover the gap (said on screen).
- Per district and per route (where the account is this month; a missing account where it was), what the new customers were
  billed and paid and how many paid anything; a chart of new, disconnected and reconnected; the list of new customers
  (window: this month, 3 or 6 months, this year) with first month, billed and paid so far, "new, not yet billed" for GH¢0;
  and the **lists behind the numbers** (disconnected this month, reconnected this month, last month's accounts not in this
  file): account, name, route, category, status last month and now, owed balance, last payment; searchable, sortable,
  exportable (`report=growth_accounts`), same scope and permissions as the customers. Audit rows and logs never hold an
  account or a name.
- A replaced upload simply stops being live, so later months are worked out again from what is live now.
- Customer rows older than the retention are pruned, so an account last seen before that would count as new again.

## 9. Settings (`config/gwl.php`, `.env`)

| Env | Default | Meaning |
| --- | --- | --- |
| `GWL_COMMERCIAL_MODULE_ENABLED` | `false` | Off: routes not registered, module hidden from navigation and Home, components refuse to mount (404), schedule off |
| `GWL_COMMERCIAL_HEAD_OFFICE_READS_REGIONS` | `false` | Head Office staff with access read every region (never write) |
| `GWL_COMMERCIAL_UPLOAD_MAX_MB` | `40` | Biggest file. PHP `upload_max_filesize` and `post_max_size` must be at least as large |
| `GWL_COMMERCIAL_UPLOAD_MAX_ROWS` | `200000` | Most sheet rows read |
| `GWL_COMMERCIAL_CUSTOMER_MONTHS_KEEP` | `36` | Months of customer rows kept (facts are kept for ever) |
| `GWL_COMMERCIAL_STAGED_FILE_HOURS` | `24` | A staged file left behind is deleted after this |
| `GWL_COMMERCIAL_PENDING_KEEP_DAYS` | `7` | A checked upload nobody published is discarded after this |
| `GWL_COMMERCIAL_EXPORT_MAX_ROWS` / `_PDF_MAX_ROWS` | `20000` / `1500` | Download caps |
| `GWL_COMMERCIAL_CACHE_SECONDS` | `600` | Cache of the computed figures (keyed by the books version) |
| `GWL_COMMERCIAL_DASHBOARD_MAX_MONTHS` | `24` | Longest report period of the Overview's Dashboard tab (section 14) |
| `GWL_COMMERCIAL_DISTRICT_ALIASES` | empty | `FILE NAME=ERP district name;...` |

**Operations.** After deploying the category groups: `php artisan migrate`, then `php artisan commercial:rebuild-facts`.
After deploying the monthly targets: `php artisan migrate` (creates `com_district_monthly_targets`, empty), then the RCOM of
each region enters the monthly targets on Commercial > Monthly targets.
A **queue worker** is required (the upload is read by a queued job, and a change of the category groups queues a rebuild; its timeout must allow ~30 minutes:
`php artisan queue:work --timeout=1800`), and the **scheduler** runs `commercial:prune-customers` daily at 03:50.

## 10. Acceptance check (the real July to November 2026 Accra West files)

The real figures are deliberately not written here (this file is in the repository): check a first import against the billing
system's own totals for the same month, which the upload preview shows per district before publishing (customers, Private
customers, sales, billing and collection).

**Checked on 28 November 2026** against the real Accra West files on a scratch MySQL database with the ERP's own regions and
districts: July matched the billing system's totals for the whole file, for category 611 and per district (no blockers, no
warnings; KANESHIE and DARKUMAN/GBAWE resolve to "Kaneshie/ Awudome District" and "Darkuman/ Gbawe District"); August,
September and October also pass with no blockers and publish in order; each month of about 14 MB is read in about a minute
with well under 100 MB of memory. The November file was partial (a small part of a month): it passes and would publish as
November with those small figures, so upload a month only once its billing is complete (a later full file replaces it).

**Checked again on 28 November 2026** against the company's August 2026 KANESHIE "Revenue Summary Report By Category - With
Grouping" (real August Accra West detail file, scratch MySQL; see section 11 for the closing balance). Customers, volume,
billing, Total Payments and the collection ratio of Private, MDAs, Others and All match the report.

**Since 1 Dec 2026 the module counts Private and Government (MDAs) only**, so the figures above for the company report's
"REPORT TOTALS" (which include the Others block) no longer apply to the module's All (= Private + MDAs); the Private and
MDAs blocks still do.

## 11. Decisions and assumptions

- **Groups (28 Nov 2026).** Private is no longer `611` only: it is the PRIVATE group of the company report (15 categories),
  so **efficiency of months already uploaded changes** (Private now holds more categories). Existing targets were kept as
  they were; the RCOM should check them against the wider Private group. Codes not listed by the Commercial team sit in
  Not counted (`confirmed` false; "Others" until 1 Dec 2026) until super_admin moves them. 601 is named "Bulk Water Sales" (the company report), not
  "Vacant". 633 (Bottled Water and Drinks Sewer) was not in the list and is Not counted, unconfirmed.
- **Monthly targets (29 Nov 2026).** Targets are one monthly value per district, group and KPI for a year (the target of
  every month), entered for Private and Government (MDAs); Total = Private + Government. The old yearly table was NOT
  converted (its figures were Private + Government combined and cannot be split); it stays unread until a cleanup drops it.
  Two typed columns (`monthly_m3`, `monthly_pesewas`) instead of a single `monthly_value`, so sales stay decimal(15,3) and
  money stays integer pesewas. Everyone with `commercial.view` now reads the targets of their reach (the screen used to be
  the RCOM's only). Efficiency is shown on the Government (MDAs) view and, as the Total, on the All view.
- **Collection = Total Payments (28 Nov 2026)**, so collection and every collection ratio of a month rise by its prior-month
  and offset payments. Months read before this change keep Paid This Month only (marked partial) until uploaded again.
- **Closing balance**: the module's closing balance is the file's net `Balance Due`. In the real August file it does NOT
  equal the company report's "Closing Balance" per category (for one district's Private block the two differ by several
  percent; the report's Opening Balance differs from the file's Previous Balance by the same kind of amount, in both
  directions per category), while customers, volume, billing and payments match exactly. The report
  probably carries balances under a different category snapshot; ask the billing team before relying on balances by category.

- **Private and Government only (1 Dec 2026).** "Others" was removed from every screen, count, chart, export, ranking, NRW
  figure, debtor list and growth figure; the stored `others` group is "Not counted", kept in the data and the reconciliation
  and never read. All = Private + Government. No row or fact was deleted.
- **The two estimates (1 Dec 2026).** `ESTIMATE` (no meter or faulty meter) and `ESTIMATED` (system generated) are kept
  apart from now on. The rows stored before held `ESTIMATED` for both, so those months cannot be split by a rebuild: their
  split is blank until the month is uploaded again ("never guess", like `collection_partial`). Data check on the raw June to
  October 2026 Accra West files (bill status against meter status): ESTIMATE on a working meter is rare (a handful a month);
  ESTIMATED on a faulty or no meter is about 5 to 10 % of the estimated bills. The bill status decides, as agreed.
- Billed account = Month Total above zero; owed = balance above zero; disconnected = `DISC` or `DISN` (since 1 Dec 2026;
  `DISO` was disconnected before). In the local data the `DISO` rows behave like a disconnection (hardly any billed, most still owing):
  confirm with the Commercial team that `DISO` should stay out.
- A route is district + code. The same code in another district is another route and is NEVER added to it. Only the same
  code of the SAME district appearing twice in a file is one route: each part is reconciled against its own subtotal and
  the figures are added together, with a warning on the preview (the real July to November files have no such repeat).
- The data sheet is chosen by name; a file whose data sheet has another name is read with a warning.
- "Share of the district" on the routes table is the share of the district's billing.
- The region on screen for regional and district staff is always their own; super_admin and Head Office (with the switch)
  pick one; the district page always shows its own district's region.
- Out of scope for now: SMS, route targets, a Head Office roll-up beyond the read switch, editing customer data (each month
  is a read-only snapshot of its file).

## 12. Tests

`tests/Feature/Commercial/` (plain PHPUnit, Transport fixtures plus Amasaman, "Darkuman/ Gbawe District" and the regional
offices; `Tests\Support\Commercial\BillingWorkbook` writes a small xlsx in the real layout, with spacer columns):
- `CommercialScopeTest`, `CommercialAccessTest`: reach, 404/403, Head Office, grants, role location rules, flag on/off (app
  rebuilt).
- `CommercialTargetsTest`: monthly targets: saving limited to the RCOM's own region (another region's district = 404, an
  officer, a district officer and a district manager cannot save, super_admin any region); blank vs zero vs negative and
  typing mistakes; thousands separators and decimals exact (57,104.48 + 900.70 = 58,005.18, year 696,062.16); the same value
  every month; year = value x 12; Total only when both exist; region totals only when complete; Private, Government and Total
  efficiency (`null` on a missing or zero target), a Not counted category never counted; year to date on
  uploaded months only; an edit changing a past month and bumping the books; copy last year without saving; audit rows hold
  counts, never values; the read-only screen for officers and district managers; the Districts page's Private | Government |
  Total tables; rankings per group; the old `com_targets` never read; `DistrictResolver`.
- `BillingUploadTest`: the data sheet after a Document map, a route repeated in its own district (added, warned) versus
  the same code in another district (kept apart), header mapping, thousands comma, 13-digit account, sentinel dates, ESTIMATE/ESTIMATED, credits; every
  refusal (multi-month, future, wrong/unknown region, unmapped district, subtotal count and amount, duplicate account, month
  total, formula, missing subtotal, blank name) with no rows kept; replace on re-upload, identical-file warning, unique live
  key; same route code in two districts; upload reach; audit contents; the Uploads screen and the HTTP upload.
- `CommercialKpiTest`: per district and segment, efficiency per group, an old `?segment=others` = Private, YTD, previous month, gap, region target, screens,
  routes, exports and their audit rows.
- `ArrearsAndGrowthTest`: bands, months owed, months in arrears, credits, stopped paying, disconnected and still owing
  (DISC / DISN, not DISO / SUSP: the one list), customer scoping (404 on another district's account), the debtors screen
  and export; new / disconnected / reconnected from the status, a new account that arrives disconnected, the baseline, the
  stock and its owed balance, the missing-account data check, the lists and their export, a gap month, a replaced upload
  recomputing the next month, growth scoping.
- `NotCountedTest`: a Not counted customer (billed, owing, disconnected) in no figure, list, chart, export, ranking, growth
  figure or account page; All = Private + Government in every service; the reconciliation reads every row; a category moved
  into Private counts after the rebuild; the breakdown's District filter (narrows, equals the district page, All districts =
  the region, 404 outside the reach and for a district user, its export); no "Others" in the Commercial services, screens
  or exports.
- `TrendsInsightsTest`: the two estimates (definitions, one customer of each, the bill status decides), billed this month
  and its % of the same total (a zero total "-"), the headline columns, arrows after the values, no Direction, the
  Efficiency column (placement, values, blank without a target), the split migration and rebuild (old months not split),
  the corrected `is_disconnected`, and the unchanged "billed on an estimate" share.
- `CategoryGroupsTest`: every confirmed code and the unmapped default (Not counted, warning, "Unknown"), 609/601 Private, 620/623
  MDAs, 651/777 Not counted, All = Private + Government, a Private target never counting for Government, Total Payments (paid + prev + offset) and the
  null ratio on zero billing, the category breakdown (report order, blocks, scoped to the viewer's district), the rebuild
  (MDA split of an old "others" total, partial months, totals check, idempotent, voided skipped, audit), the mapping screen
  (super_admin only, audited by code and group names, rebuilds the facts, bumps the books version, nothing deleted), the old
  `?segment` values, the MDAs view and the Overview's MDAs line and unmapped notice.
- `RankingsTrendsAndPruneTest`: `rankingPeers()` columns, ties, no-target districts, the sentence; trends with fewer and
  with 3 months, meter health; the prune command and its retention setting.
- `NrwCalculationTest`, `NrwAccessTest` (both on `NrwTestCase`): see section 13.
- `CommercialDashboardTest`: the Dashboard tab (section 14): period sums, To-month snapshots, target x live months (a
  skipped month not counted), All = Private + Government and a year without a target, previous period and none, swap /
  fallback / 24-month cap, year to date unchanged, 12-month gaps, two groups = All, the value labels of the bars (payload,
  component, PDF), heat rows (districts, own routes, district + code), bands, summaries,
  district user's peer data (ranking columns pinned), 404 District select, every kind of reach, arrears ages permission,
  each tab's own queries, the cache key, the flag, and the PDF (type, permission, 404, layout from the screen's payload,
  audit row of ids and counts).
- `BreakdownTest`: the Breakdown tab (section 15), on invented data only: every table's Total = the sum of its rows = the
  route facts (Private, Government, All), Total Arrears - credits = closing balance; A (labels, Other / blank status, DISC and
  DISN tagged, DISO and SUSP not, sentence, order); B (the four statuses, Other, both estimates and their tooltips, the estimate
  share, arrears on unbilled, doughnut texts adding up to 100.0, zero slices dropped); C (every band edge, shares adding up to
  100.0, averages to the pesewa, a NULL water charge); D (district + code kept apart, ranking and ties, top 10 of 12, the
  totals and share); a district user, 404 on another district, no `view_customers` = no tab / 403 / export 403, a Not counted
  account nowhere, `?segment=others` = Private, the screen (tooltips, value labels, no account), Excel sheets and audit row,
  the PDF's strings; and a scan that "Owed" is left only on the per-account columns.

## 13. Non-revenue water (NRW, added 29 Nov 2026)

NRW for a district and a month = water supplied minus water billed, as a share of water supplied. **Every NRW figure is
indicative**: the bill month and the meter month carry the same label but are not the same instant. There is **no NRW
target** (no setting, no column): ranking and trend only.

**It needs BOTH modules.** With `GWL_COMMERCIAL_MODULE_ENABLED` or `GWL_DISTRIBUTION_MODULE_ENABLED` off, no NRW route,
sidebar entry, Overview line or export exists (routes register at boot); a component mounted anyway says which module is off
and shows nothing else. `NrwService::enabled()` is the one test.

### 13.1 One calculation: `Services/Commercial/NrwService`

The Commercial NRW screen, its charts, the ranking, the Overview's "Things to look at", both exports and the Distribution NRW
view all call it. Never add a second implementation (no SQL twin, nothing in Blade or Livewire).

| Figure | Definition |
| --- | --- |
| `supplied_m3` | The SIV **Volume supplied** Distribution STORED (`dist_siv_readings.volume_supplied`, written only by `SivService::supplied()`). Read only through `Services/Distribution/SupplyReader`; NRW never recomputes Final - Initial and Commercial never queries the SIV table (a test scans the Commercial folders). |
| `billed_m3` | Sales (the `Consume` m3) of **ALL customers** (All = Private + Government (MDAs); a Not counted category is never added: it held 0.000 m3 in the local data), from the facts of the live upload (`FactReader::districtFiguresBySegment()` + `CommercialKpiService::pick(..., 'all')`). Never Private only; never the customer rows. |
| `nrw_m3` | supplied - billed (bcmath, scale 3). A negative one (billed more than supplied) is kept as it is and flagged "check meters or timing" (`negative`), never clipped to 0. |
| `nrw_pct` | nrw_m3 / supplied x 100, one decimal; `null` ("-") unless supplied > 0. |
| `billed_per_100_supplied` | billed / supplied x 100; same rule. |
| `estimated_share` | Bills billed on an estimate (either estimate) / customers, the billing analytics' definition (unchanged by the split) (`CommercialKpiService::share()`, as on Trends). It is a share of CUSTOMERS, not of billed volume (the facts keep no estimated volume). Commercial only. |
| `billed_rate` | Billing for the period (Month Total, all customers) / billed m3, in pesewas per m3. Needs `commercial.view`. |
| `value_lost` | nrw_m3 x billing / billed m3, in pesewas, **only when nrw_m3 > 0 and billed > 0**, else blank. Indicative. Needs `commercial.view`. |

**Join.** By `district_id` only (SIV says "Darkuman/ Gbawe District", the file `DARKUMAN/GBAWE`; the file name meets the ERP
district in `DistrictResolver` as before). A district with only one side shows the missing side as a status, never as 0.

**Status** (exactly one per district-month, the first that applies, `NrwService::STATUS_ORDER`):

1. `no_supply`: SIV not entered (no live reading).
2. `no_billing`: no live upload of the region for the month, or the district is not in it.
3. `supply_not_positive`: Volume supplied is zero or negative.
4. `reading_gap`: the Initial reading differs from the Final of the district's previous live reading by more than
   `NrwService::GAP_TOLERANCE` (0.010 m3, the one tolerance). A first month has no gap.
5. `ok`.

Only `ok` rows are ranked and added into a region total; `reading_gap` and `supply_not_positive` rows still show their NRW
with the warning (never hidden, never corrected). SIV itself enforces one continuous meter (Initial = previous Final), so
`reading_gap` can only come from data changed outside `SivService` (an import or a direct fix): it is a safety net.

**Region total** = the same `evaluate()` on the summed inputs of the `ok` districts (supplied, billed, billing, estimated,
customers); the others are listed under it with their status. **Trend**: the 12 months ending at the month on screen, per
district and for the region (each month's `ok` districts); a non-ok month is a gap (`null`) with its reason. The optional
3-month rolling NRW % = (sum of NRW m3) / (sum of supplied m3) of the window, only when all three months are `ok`.

**Months**: the region's live billing months plus the months with SIV in its districts, newest first. Default: the latest
month present on both sides.

**Caching**: the payload (arrays and scalars only) is cached `gwl.commercial_cache_seconds`, keyed by the viewer's reach
(`CommercialScope::keyFor()` or `DistributionScope::keyFor()`), the region, the month, whether money is shown, the district
ids, `CommercialBooksVersion` AND `DistributionBooksVersion` (new: bumped by `SivService` after every record, edit and void).
A change on either side is seen the next time it is read.

### 13.2 Screens and access

- **Commercial > Non-revenue water** (`commercial.nrw`, `/commercial/nrw`, `commercial.view_nrw`): region and month pickers;
  the district table (supplied, billed, NRW m3, NRW %, billed per 100 supplied, estimated bills %, billed rate and value of
  water lost with `commercial.view`, status chip, note); the region total row (OK districts, footnote); the 12-month trend
  (region or a district, NRW % line with the optional rolling line, NRW m3 bars; gaps carry their reason in the tooltip and
  the table view); the ranking. A district name opens its District page (only with `commercial.view`). Reach is
  `CommercialScope` (a district picked for the trend is re-resolved inside it: 404 outside). It is a sidebar entry beside
  Trends: the module has no Billing or Collection tabs (those are KPI cards on the Overview).
- **Ranking** (`NrwService::rankingPeers()`): the second and last use of `CommercialScope::peerDistricts()` (asked with
  `commercial.view_nrw`), the viewer's region's commercial districts (never Head Office or the regional office), `ok` months
  only, NRW % lowest first, ties share a rank, one month. Each row carries ONLY `NrwService::RANK_COLUMNS` (`name`,
  `nrw_pct`, `rank`, `is_you`); nothing else about a peer (not a status, a volume or how many are unranked).
- **Overview "Things to look at"** (`NrwService::insights()`, handed to `InsightService`): the highest NRW % of the month,
  the districts with no supply entered, a reading gap, a supply that is not positive, a negative NRW. Only for holders of
  `commercial.view_nrw`, and only once Distribution has recorded some supply in the region in the last 12 months.
- **Exports** (`commercial.export.nrw`, `/commercial/export/nrw/{xlsx|pdf}?month=&region=`): `commercial.export` AND
  `commercial.view_nrw` (route and controller); layout `CommercialExportService::nrw()` through the shared
  `TitledReportExport` / `exports.report-pdf` (text stays text, figures are number cells, "-" for no figure); money columns
  only with `commercial.view`; cap `gwl.nrw_export_max_rows` (`GWL_NRW_EXPORT_MAX_ROWS`, 2000, district rows + trend rows);
  one audit row `commercial.export_nrw_{format}` with the period, region id and counts only.
- **Distribution > Non-revenue water**: docs/22-module-distribution.md section 12 (same service, volumes only).
- The shared chart (`x-ui.chart`) gained `gaps` (keep `null` as a gap instead of 0) and `notes` (a reason per label, in the
  tooltip and the table view); other charts are unchanged.

| Permission | Granted to | Meaning |
| --- | --- | --- |
| `commercial.view_nrw` | `super_admin`, `regional_commercial_manager`, `commercial_officer`, `district_manager` | The Commercial NRW screen, read-only, same reach as `commercial.view`. Value of water lost and the billed rate also need `commercial.view`: without it the payload has no money keys at all. |
| `distribution.view_nrw` | `super_admin`, `distribution_officer`, `district_manager` | The Distribution NRW view (volumes only). |

Granted by migration `2026_11_29_000002_seed_nrw_permissions` (no table) and mirrored in `PermissionSeeder`,
`CommercialRolePermissionSeeder` and `DistributionRolePermissionSeeder`. Every role concerned already had its module, so no
`module_access` row and no `RoleGrantPolicy` change was needed (the roles' location rules are unchanged).

**Acceptance check (local data, 29 Nov 2026).** For the one district with SIV readings, September 2026: supplied (Final -
Initial) minus billed (Private + MDAs; the Not counted categories held no volume) gave the NRW % the Commercial team
worked out by hand. Over January to November 2026 and the commercial districts of three regions, almost every district-month
was `no_supply` (only one district has SIV so far), one was `no_billing` (SIV in, no upload for that month), none was
`supply_not_positive` or `reading_gap`, and three were `ok`. The figures are not written here.

## 14. Dashboard tab (added 30 Nov 2026)

Commercial > Overview has three tabs in the page header (the third, **Breakdown**, is section 15), plain links with `aria-current="page"`: **Overview** (the page of
section 6, unchanged) and **Dashboard** (`commercial.home?tab=dashboard`; any other `tab` value is the Overview). No new route
name, sidebar item or permission: anyone who opens the Overview opens the Dashboard, and the sidebar's Overview item stays
active on both. Each tab runs only its own queries (the Overview never builds the dashboard payload and the other way round),
and the Overview's `month` and the Dashboard's `from` / `to` are separate.

### 14.1 The report period (`DashboardService::period()`)

- `from` and `to` (`YYYY-MM`) are two selects listing the region's **uploaded** months (the Month picker's list). Never
  trusted: either one not an uploaded month of the region on screen (which also covers a month outside the reach) = the
  default; From after To = swapped; a span longer than `gwl.commercial_dashboard_max_months`
  (`GWL_COMMERCIAL_DASHBOARD_MAX_MONTHS`, 24) is cut to that many calendar months ending at To (it starts at the first
  uploaded month inside). **Default: the latest uploaded month alone**, so the Dashboard opens on the Overview's month.
- A month in the range with no upload is skipped and said in one line ("1 month in this period has not been uploaded").
- No dual-handle slider: the two selects are the control.

### 14.2 What the period means (written ONCE: `DashboardService` composes, `CommercialKpiService` defines)

| Figure | Over the period |
| --- | --- |
| Sales, Billing, Collection (= Total Payments) | The **sum** of the uploaded months of the range (`CommercialKpiService::periodKpis()`). |
| Customers, Arrears | **Snapshots of the To month** (never added up). Arrears = balances above zero, a credit never netted. |
| Target | Per year, the monthly value x the range's uploaded months in that year, added up (`periodTarget()`); blank if any year with months has no target (never a partial sum). Year to date is the special case January..month (build() now goes through `periodTarget()`; every existing figure is unchanged). |
| Efficiency | Summed measured actual / the period's target: Private, Government (MDAs), the Total on All (All = Private + Government); blank without a target. Region target: `regionTarget()` per year (blank unless every district with figures in that year's months has one). |
| Arrows | Flows and efficiency (in percentage points) against the **same number of uploaded months just before From**; customers and arrears against the last uploaded month before From. When there are not enough earlier months: "No earlier period to compare with". |
| Partial collection | The usual notice when any month of the range is `collection_partial`. |

### 14.3 The page, top to bottom

Toolbar: region (readers of several regions), From, To, **District** ("All districts" or one; only for people who read a
whole region: regional office, Head Office reading regions, super_admin; re-resolved inside `CommercialScope` with
`districtsIn()` + the region on screen, so a sibling, another region or a non-number is a **404**), the group switch (Private
by default) and its "What is in ...?" note. A district user has no District select and sees their own district (named in the
page description).

1. **Eight cards** (four across, two on tablets, one on phones), pale blue, icons `public/images/commercial/*.png` (decoration,
   empty `alt`): Customers, Sales (m3), Billing (GH¢), Collection (GH¢), Total Arrears (GH¢), then Sales / Billing / Collection
   efficiency with "x of y target" for the period. A rise in Total Arrears is shown red.
2. **Billing and collection by month** (`x-ui.chart` line): billing as a filled line, collection as a line, each month's
   target dashed (when the view has one; on All it is the Total target and is labelled so; the lines are all customers, as
   the cards). The 12 calendar months ending at To from `TrendService`'s series; a month not uploaded is a gap with a note.
3. **Billing by customer group** (doughnut): **two groups**, Private and Government (MDAs), for the period, whatever the
   switch; the legend gives each group's billing and collection / billing (`collectionRatio()`, "-" on zero). The two add up
   to All.
4. **Total Arrears by days since last payment** (horizontal bars): `ArrearsAgeService::districtSummary()` for the To month,
   Total Arrears per band. The bands are its `BANDS`: **six**, the five age bands plus "Never paid". They read customer rows, so the card exists
   only for holders of `commercial.view_customers`; for anyone else the key is absent from the payload (and the PDF). Each
   bar shows its Total Arrears after it ("GH¢ 1.25M").
5. **Collection efficiency by district** (horizontal bars, a line at 100%): every district of the region for the period, the
   picked district marked. **Only for people who read a whole region**: a district user never gets this key. Each bar shows
   its efficiency after it ("96.6%", or "No target").
6. **Collection ratio by month** (a real `<table>`, the 5 calendar months ending at To): rows are the districts (region
   reader with All districts) or the routes of one district (a district user, or a region reader who picked a district;
   keyed `district_id-code`, named "Amasaman District 4601"); an empty cell is a month not uploaded; the value is always
   printed; bands `CommercialKpiService::RATIO_BANDS` (90 and over, 85 to under 90, 80 to under 85, under 80) with a legend.
7. **District summary** (districts: customers and Total Arrears (with its tooltip) at To, sales, billing, collection, collection efficiency of the
   view, a region total; names link to the district page) or **Route summary** (one district's routes: the same, with the
   collection ratio instead, since routes have no targets).
8. **Where districts stand**: podium and list, collection efficiency for the period, **fed ONLY by
   `RankingService::rankingPeers()`** (its new optional `$from` sums the period through `CommercialKpiService::peerPeriodKpis()`;
   still ONE call of `peerDistricts()`, the same pinned `COLUMNS`, sorting, ties and group rule; the group follows the switch,
   Total on All).

Footnotes under the page say what efficiency counts, that flows are summed and snapshots are the To month, and what the
arrows compare with.

### 14.4 Cache, PDF, audit

- The payload (arrays and scalars only) is cached `gwl.commercial_cache_seconds` under `DashboardService::cacheKey()`: the
  reach (`CommercialScope::keyFor()`), region, district, from, to, group, whether arrears ages are shown, and
  `CommercialBooksVersion`.
- **PDF** (`commercial.export` with `report=dashboard`, `format=pdf`, and the screen's `from`, `to`, `segment`, `district`,
  `region`; `xlsx` is a 404; the button shows with `mayExport()`): the controller resolves the district exactly as the screen
  (404 outside), asks `DashboardService::build()` for the SAME payload, and `CommercialExportService::dashboard()` lays it out
  (all wording there; `exports.commercial-dashboard-pdf` only places arrays). A4 landscape, two pages: heading, cards, monthly
  chart (with its numbers in a table under it), groups; then ages, efficiency by district, heat table, summary, ranking,
  notes. Charts are inline SVG data URIs from `DashboardChartSvg` (draws the given numbers only); icons are data URIs; heat
  fills come from `RATIO_BANDS['…']['pdf']`; values are printed on every bar, slice and cell. Keys absent from the payload
  are never printed.
- One audit row `commercial.export_dashboard_pdf` per download, written after the PDF exists: from, to, months, segment,
  region id, district id, and row counts. Never a figure, name or amount.

### 14.5 Shared chart additions (`x-ui.chart`, other charts unchanged)

On a line chart a series may set `fill` (its own area) or `dashed` (a dashed reference line); `reference` (`['value' => 100,
'label' => '100%']`) draws a line across the value axis; `center-text` replaces a doughnut's summed total with a text from
the service.

**Value labels** (1 Dec 2026): `value-labels` (one ready-made string per label) draws that text just after the end of each
bar of the first series (above it on a vertical bar chart), with room reserved at the right so nothing is clipped, coloured
from the theme when drawn (light and dark), on `bar` / `hbar`, and since 3 Dec 2026 on a `doughnut` (the string is drawn in white at the centre of its slice and skipped on a
slice too thin to hold it); a line chart ignores it. It is the small Chart.js plugin
`gwlValueLabels` in `resources/js/charts.js` (no package, no CDN): the browser only draws the strings, it never calculates or
formats a figure. The strings come from the payload (`DashboardService::owedLabel()` / `efficiencyLabel()`, as `value_label`
on each row); the "Table" toggle still shows the values. Used by the Dashboard's "Total Arrears by days since last payment" and
"Collection efficiency by district" and by the four charts of the Breakdown tab (section 15). The PDF prints the same strings
on its bars (`DashboardChartSvg::bars()`, `columns()`) and slices (`doughnut()`).

## 15. Breakdown tab (added 3 Dec 2026)

`commercial.home?tab=breakdown`: the third tab of Commercial > Overview. One month (the month select of the Overview), the
group switch (Private by default, Government (MDAs), All) and, for people who read a whole region, the same **District**
select as the Dashboard (re-resolved inside `CommercialScope::districtsIn()` + the region on screen; a sibling, another
region or a non-number is a **404**). It reads customer rows, so it needs `commercial.view` **and** `commercial.view_customers`:
without the second the tab link is not shown and the tab answers 403. A district user sees their own district only. No new
route name, sidebar item, permission or migration (the grouped queries use the existing `(upload_id, district_id, ...)` index).

### 15.1 One evaluator: `Services/Commercial/BreakdownService`

Every figure of the tab, its Excel and its PDF comes from `BreakdownService::build()` (nothing in Blade, Livewire, JS or the
export views). Customer rows are read only through `CommercialScope::customers()` + `CategoryGroups::applyToCustomers()`, so
a Not counted category never appears; the live upload of the month only; grouped SQL queries, never a loop over customers.
The payload (arrays and scalars only) is cached `gwl.commercial_cache_seconds` under `commercial:breakdown:` + the reach
(`keyFor()`), region, month, group, district and `CommercialBooksVersion`. No account name or number is in it.

Shared columns (A, B and D): accounts, billing (`Month Total`), collection (Total Payments, `totalPaymentsSql()`), collection
ratio (`CommercialKpiService::collectionRatio()`, "-" on zero billing), **Total Arrears** (`totalArrearsSql()`: balances
above zero) and closing balance (net `Balance Due`); credits are kept beside them so Total Arrears - credits = closing
balance. Both headings carry their info tooltip. Every Total row is the same customers as the month's facts.

- **A. Account status**: one row per code of `Vocabulary::ACCOUNT_STATUSES` found (label "Active, billing (ACTB)", trimmed
  and upper-cased), sorted by Total Arrears high to low then the code, and **"Other / blank status" last** = Total - the known
  rows (shown only when it holds anything). `DISC` / `DISN` rows carry a "disconnected" tag (`Vocabulary::isDisconnected()`, the
  one list); sentence "Accounts that are disconnected (DISC, DISN) hold GH¢ X, Y% of the Total Arrears." Horizontal bars of
  Total Arrears, each with its value ("GH¢ 1.3M", `Format::money1()`).
- **B. Bill status**: REGULAR, the two estimates ("Estimate (System Generated)", "Estimate (No meter or Faulty Meter)" with
  the tooltips of `Vocabulary::ESTIMATES`), UNBILLED, and Other (blank or any other status) = Total - the known rows. Labels in
  `Vocabulary::BILL_STATUS_LABELS`. Sentence: accounts billed on an estimate (both, share of accounts) and the Total Arrears
  on unbilled accounts. Doughnut of accounts with each slice's share printed on it; empty slices are dropped (the table keeps
  every status).
- **C. Consumption bands** (`BreakdownService::BANDS`, the one place; `Consume` m3, **lower edge excluded, upper edge
  included**): 0 (no usage), up to 5, 5 to 10, 10 to 20, 20 to 50, 50 to 100, 100 to 500, over 500 (so 5 is "up to 5" and
  5.001 is "5 to 10"). One SQL `CASE` built from the constant's decimal edges (no floats). Columns: accounts, % of accounts,
  water charge, % of water charge, average water charge per account. A NULL water charge (a row read before it was kept) is
  counted in Accounts and left out of the charge, its share and the average, with a line saying how many. Sentence: how much
  of the water charge the over-500 band makes up. Vertical bars of accounts, each with its count.
- **D. Top 10 routes by Total Arrears**: from the route facts (`FactReader::routeFiguresIn()`, live upload, the group), a
  route is ALWAYS district + code ("Amasaman District 4601"), ranked by Total Arrears then the name; the top 10, a "Top 10
  routes" total, an "All routes" total and the top 10's share of the Total Arrears. Each route links to its district page with
  the route search filled in. Horizontal bars with values. Shown even when the month's customer rows are gone (only the facts
  are needed); A to C then say the customer rows are not kept.

**Percentages** (C and the doughnut) are rounded to one decimal by largest remainder (`BreakdownService::shares()`), so the
shown shares add up to exactly 100.0%; `null` ("-") on a zero whole. Other shares use `CommercialKpiService::share()`.

### 15.2 Exports (`report=balances`)

`commercial.export` with `report=balances`, `format=xlsx` or `pdf`, and the screen's `month`, `segment`, `district`, `region`
(the key is `balances` because `report=breakdown` is the category breakdown's export). Needs `commercial.export` AND
`commercial.view_customers` (403); the district is resolved exactly as on the screen (404 outside). Both are built from the
SAME `BreakdownService` payload; `CommercialExportService::balances()` / `balancesPdf()` hold all the wording.

- **Excel** (shared `TitledReportExport`): a Notes sheet, then "Account status", "Bill status", "Consumption bands", "Top 10
  routes" (labels stay text, money and counts are numbers).
- **PDF** (`exports.commercial-balances-pdf`, A4 landscape): each section is its table beside its chart, drawn by
  `DashboardChartSvg` (`bars()` for A and D, `doughnut()` for B, `columns()` for C) printing the payload's own value strings.
- One audit row `commercial.export_balances_{format}`: month, group, region id, district id and the row count of each table.
  Never a name, an account number, a route or an amount.

## 16. Assistant and revenue forecast (added 6 Dec 2026)

The read-only Commercial assistant (Commercial > Assistant, `commercial.use_agent`) and its report files are described in
`docs/24-agent-platform.md` (sections 5 and 7). It reads only through this module's services and `CommercialScope`.

**Revenue forecast** (`Services/Commercial/RevenueForecastService`, the only forecast; docs/24 section 6): billing and
collection per group from the live uploads in the person's reach, a least-squares line in bcmath on pesewas over at most 24
uploaded months (a month not uploaded is a gap, never 0; collection-partial months are left out of the collection fit),
range +/- 2 x RMSE, whole pesewas, nothing below `GWL_COMMERCIAL_FORECAST_MIN_MONTHS` (6) usable months, and always
"Indicative, not a target." There is no forecast target and no screen of its own: it is read by the assistant
(`get_forecast`, the `table.forecast` report slot) and by `php artisan commercial:forecast-backtest {region}`.

`commercial.view_customer_details` (migration `2026_12_06_000004`): full debtor names and account numbers in assistant report
files only (initials and last 4 digits otherwise); the Debtors screen and export are unchanged.
