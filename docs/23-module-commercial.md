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
| Groups | **PRIVATE, MDAs and OTHERS**, exactly as the company's "Revenue Summary Report By Category - With Grouping" groups the service categories (section 1.1). **All** is never stored: it is the sum of the three (the report's REPORT TOTALS). Screens open on Private; the switch offers Private / Government (MDAs) / Others / All, with a "What is in ...?" note listing the categories of the chosen group. The group whose key is `mda` is labelled "Government (MDAs)" in the switch and "Government" in narrow table headings (`Vocabulary::SEGMENTS` / `SHORT_LABELS`). | `CategoryGroups` (the ONLY mapping; it alone reads `com_category_groups`) |
| Unmapped category | A code that is not in `com_category_groups`, or a blank category: counted under **Others**, shown as "Unknown (777)" / "Unknown", listed with its customer count as a **warning** on the upload preview (never a block) and in a notice on the Overview for super_admin. A code in the table that nobody has assigned yet (`confirmed` false) sits in Others **without** a warning. | `CategoryGroups::isMapped()`, `unmappedIn()` |
| Sales | Volume in m3, the `Consume` column (the report's "Volume Total", actual + average) | `BillingUploadService` (stored), `FactReader` (summed) |
| Billing | `Month Total` (the report's "Billing For Period") | same |
| Collection | **Total Payments** = `Paid This Month` + `Prev Month Payment` + `Offset Payment` (the report's "Total Payments"; its Collection Ratio is Total Payments / Billing For Period). The first build used Paid This Month only. | `CommercialKpiService::totalPayments()` and its SQL twin `totalPaymentsSql()` (the ONE definition) |
| Revenue adjustment | The `Adjusted` column (kept in the facts) | `BillingUploadService` |
| Closing balance | The net `Balance Due` (credits included), kept in the facts beside "owed" | same |
| Billed account | Month Total above zero | `BillingUploadService::addFigures()` |
| Owed (arrears) | Balances above zero only. A negative balance is a customer credit and is **never netted**. | same, `ArrearsAgeService` |
| Meter status | `W` working, `F` faulty, `N` no meter, `U` / blank / anything else unknown | `Vocabulary::meterStatus()` |
| Bill status | `REGULAR`, `UNBILLED`; both `ESTIMATE` and `ESTIMATED` are estimated | `Vocabulary::billStatus()` |
| Account status | The billing system's codes: `ACTB` active billing, `ACTN` active non-billing, `DISC` disconnected, `DISN` disconnected non-pay, `DISO` disconnected others, `CNTL` control account, `HOLD` holding billing actions, `NFLO` no flow, `SUSP` suspended, `TRFR` transferred, `VACN` vacant account (shown as "Active, billing (ACTB)") | `Vocabulary::ACCOUNT_STATUSES`, `statusLabel()` |
| Disconnected | Status `DISC`, `DISN` or `DISO` | `Vocabulary::isDisconnected()` |
| Category names | Shown as "Domestic Metered (611)", from `com_category_groups`; an unmapped code "Unknown (777)" | `CategoryGroups::label()` (`Vocabulary::categoryLabel()` forwards to it) |
| "None" dates | `1900-01-01` and `2000-01-01` (stored as NULL) | `Vocabulary::isSentinelDate()` |
| Monthly target | ONE value per district, group (Private, Government) and KPI for a year, typed by the RCOM: it is the target of **every month** of that year (section 2.2). Nothing is divided by 12. Blank = no target. | `TargetService` (the only writer), `CommercialKpiService::monthTarget()` / `segmentTarget()` |
| Total target | Private + Government, only when **both** exist (never a partial sum; the screen says which one is missing). Computed, never typed, never stored. | `CommercialKpiService::totalTarget()`, `missingTargets()` |
| Year's target | The monthly value x 12 (per group and Total, same blank rules) | `CommercialKpiService::yearTarget()` |
| Efficiency | Actual / that month's target x 100: Private and Government each on their own actual, Total = (Private actual + Government actual) / Total target. `null` on a missing or zero target (blank, never 0, never carried over from another year). **Others is never part of any efficiency**: Others has no target; the All view shows the actuals of everything but its efficiency is the Total one, labelled "Total (Private + Government), Others not included", with the Others amount left out in a tooltip. Green from 100 %, amber from 85 %, red below. | `CommercialKpiService::efficiency()` |
| Year to date | The actuals of the months of the year with a live upload, against the monthly value x the number of those months (a month never uploaded does not count against the district). "Of the year's target" = the year-to-date actual / (value x 12). Both blank without a target. | `CommercialKpiService` |
| Region target | Sum of its districts' monthly values (per group and for Total), blank unless every district with figures that year has one | `CommercialKpiService::regionTarget()` |
| Collection ratio | Collection (Total Payments) / billing ("GH¢ 103 collected for every GH¢ 100 billed"); `null` on zero billing, shown as "-" (never "#Error" or 0) | `CommercialKpiService` |

### 1.1 The category groups (`com_category_groups`, confirmed by the Commercial team from the Accra West report)

| Group | Codes |
| --- | --- |
| PRIVATE | 601 Bulk Water Sales, 605 Tanker Service, 609 Non Residential, 610 Commercial Water Sale, 611 Domestic Metered, 612 Commercial, 613 Industrial, 614 Private Institution, 615 Sachet Water, 618 Industrial Sewer, 627 Post & Telcom, 630 Bottled Water and Drinks, 631 Intra Comp Sales, 635 Tanker Owners, 643 Metered Standpipes |
| MDAs | 620 Security Services, 621 Ministries\Departments\Agencies, 622 Metropolitan\Municipal\District Assemblies, 623 1st Cycle Institution, 624 2nd Cycle Institution, 629 3rd Cycle Institution |
| OTHERS | 651 Reconnection Fee, 652 New Service Connection Fee, 654 Transport Charges, 662 Rental From G. House, 672 Transport Hire, 674 Other Revenue, 999 Unknown, and every unmapped or blank category |
| OTHERS, not yet assigned (`confirmed` false) | 602 Bulk Supply Free Zones, 616 Domestic Sewer, 617 Commercial Sewer, 619 Institution Sewer, 625 Municipal Sewer, 626 Government Sewer, 628 Broadcasting, 632 Ports and Harbours, 633 Bottled Water and Drinks Sewer, 641 Standpipes, 642 Hand Pumps, 653 Meter Rent Charges |

- Seeded by migration `2026_11_28_000005_group_commercial_categories_and_total_payments` and mirrored by
  `CommercialCategoryGroupSeeder` (which only adds a missing code, so it never undoes a regrouping).
- **Never hard-code a category code or a list of codes** outside `CategoryGroups` (tests excepted). A segment filter on
  customer rows is `CategoryGroups::applyToCustomers()` (a sub-query on the table: Private / MDAs = its codes, Others =
  everything else, unmapped and blank included); facts carry their group in `segment`, written from `CategoryGroups` when the
  facts are built.
- **Only `super_admin` edits the mapping** (Commercial > Settings > Category groups, `commercial.categories`): code, name,
  group, confirmed; a new code can be added; nothing is deleted. `CategoryGroups::save()` audits one `commercial.category_group`
  row per changed code (the code, the group before and after, and the NAMES of the fields that changed: never a category
  name), bumps the books version of every region, and queues `RebuildCommercialFacts` (a queue worker is needed): until it
  has run, the KPI screens still show the old grouping while the customer lists already show the new one.

Money is integer **pesewas** (`Services/Commercial/Money` is the only converter); volumes are `decimal(15,3)` strings handled
with bcmath (`Volume`, `Decimal`), never floats. A spreadsheet number arrives as a PHP float and is read back as its decimal text.

## 2. Data

| Table | One row per | Notes |
| --- | --- | --- |
| `com_uploads` | uploaded file (ONE month of ONE region) | `collection_partial` = the month's collection lacks prior-month and offset payments (read before they were kept, or the file has no such column; shown on screen and in exports). Status `queued` -> `processing` -> `pending` (checked) / `failed` -> `live` -> `voided` (replaced or withdrawn); `discarded`. `live_period` = `period_month` while live, NULL otherwise; unique `(region_id, live_period)` (MySQL has no partial index). `file_hash` (sha256) warns on an identical re-upload. `checks` (blockers, warnings) and `preview` (district totals) are JSON. |
| `com_category_groups` | service category code (string key) | name, `segment` (private / mda / others), sort order (the report's order), `confirmed` |
| `com_customer_months` | upload x account | district, route code, account no, account name, meter no, category (its group is looked up, never stored), account status, `is_disconnected`, meter status, bill status, readings, consume, water charge, month total, previous balance, paid this month, prev month payment, offset payment (both NULL on rows read before 28 Nov 2026), adjusted, balance due, last read and pay dates. Indexes `(upload_id, district_id, account_no)`, `(account_no)`, `(upload_id, district_id, route_code)`. No phone or e-mail (the file has none). |
| `com_route_facts` | upload x district x route x segment (private / mda / others) | accounts, billed accounts, volume, water charge, billing, collection (Total Payments) and its parts paid / prev month / offset, adjusted, closing balance (`balance_due`), owed, credit, owing accounts, unbilled / estimated / estimated-on-a-faulty-meter / faulty-or-no-meter / disconnected counts |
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
**Run it once after `php artisan migrate`.** Old customer rows have no Prev Month Payment / Offset Payment, so a rebuilt old
month is marked `collection_partial` ("collection excludes prior-month and offset payments") until it is uploaded again:
re-upload the months already published to get the full Total Payments.

### 2.2 Monthly targets (`TargetService`, the only writer; added 29 Nov 2026)

- The RCOM enters **one monthly value per district, per KPI, per group (Private, Government (MDAs)), for a year**, and that
  single value is the target of every month of the year (Amasaman, Sales, Private, 2026: 57,104.48 m3, and each of the 12
  months is measured against 57,104.48). Total = Private + Government and the year's target (x 12) are worked out by
  `CommercialKpiService`, never typed or stored. Others has no targets.
- **The old yearly targets were not converted.** They were entered as Private + Government combined and cannot be split, so
  carrying them over would give wrong efficiencies. `com_targets` is left untouched and unread (a test scans `app/` and the
  views for it); the new table starts empty and every view says "Targets for 2026 have not been set yet" until the RCOM
  enters the real monthly figures. A later cleanup migration drops `com_targets`.
- **Writing** needs `commercial.manage_targets` AND the regional-office reach: the RCOM for the districts of their OWN region,
  `super_admin` any region (`CommercialScope::authorizeRegionWrite()`: 404 for another region, 403 for read-only staff). A
  district id outside the actor's reach (another region, Head Office, the regional office) is a **404**, decided before
  anything typed is validated, and the districts are re-read inside the actor's scope (`lockForUpdate`) in the transaction.
- Input accepts thousands separators (`,` or a space between groups of three: `57,104.48`, `57 104.48`), up to 2 decimals for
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
`commercial.upload`, `commercial.manage_targets`, `commercial.export`.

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

**File format** (verified from the real July to November 2026 Accra West files: 66,829 customers, 244 routes, 13.8 MB a
month): two sheets, a **"Document map" FIRST** (route links only) and the data sheet `rptBillingDetails_ExP`; a filter cell `BILL PERIOD: July-2026 - July-2026` / `REGION: ACCRA WEST` (two lines in one cell);
then per route a group row (`AMASAMAN 4601`), a header row starting `Account #`, the customer rows, and a subtotal row whose
text reads `Customer Count: 1,089`.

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

- **Overview** (`commercial.home`): month picker (latest uploaded month by default), Private / Government (MDAs) / Others / All;
  three cards (Sales, Billing, Collection) with actual, the month's target (the year's monthly value), efficiency ring, the
  share of the year's target so far, and an arrow on the previous uploaded month. The cards follow the switch: Private and
  Government their own target, Others no target and no efficiency, All the Total target and efficiency ("Total (Private +
  Government), Others not included", with the Others amount left out). "Districts at a glance" (collection efficiency and
  ratio); "Things to look at" (`InsightService`, built from the overview payloads only, including "Government (MDAs) owe GH¢ X
  and paid GH¢ Y this month" and "Targets for 2026 have not been set yet"); for super_admin, a notice of the categories that
  are not in a group.
- **Districts** (`commercial.districts`): for each KPI (Sales m3, Billing, Collection) a table with **Private | Government |
  Total** columns, a row per district and the region total, with a toggle **Actual | Target | Efficiency** above the three
  tables (`CommercialKpiService::groupGrid()`). Total is always Private + Government (Others excluded; a footnote says so).
  Then the collection ratio (Private | Government | Total) and the **category breakdown** of the region. A district-confined
  user is redirected to their own district's page.
- **Category breakdown** (`CommercialKpiService::breakdown()` / the district payload), laid out like the company report:
  PRIVATE, MDAs and OTHERS blocks, a row per category with customers (code and name), a block total and the REPORT TOTAL;
  columns customers, volume, billing, collection, collection ratio ("-" on zero billing), owed and closing balance. Same reach
  (a district user sees only their district). Also in the district and overview exports.
- **District page** (`commercial.district`): month and year-to-date KPIs (target so far = value x months uploaded, the
  year's target, "of the year's target"), month-by-month charts (actual bars against the monthly target as a flat line: the
  target is the same every month; on All the actual is Private + Government),
  routes needing attention (lowest collection ratios, customers with no billing, collection far above billing = "check late
  payments"), and the routes table (search, sort, filter): sales, billing, collection, collection ratio, share of the
  district's billing, owed. Routes have no efficiency. Then the category breakdown of the district (every group, whichever
  group is on screen).
- **Where you stand** (`commercial.rankings`): per KPI, a group selector **Private (default) | Government | Total**; ranking
  on that group's efficiency with a podium, the viewer's district highlighted, actual figures of that group for every peer
  (Private + Government for Total), ties sharing a rank, "You are 2nd of 5 on collection"; a district with no target for
  that group is shown by its actual only, with a note. Fed only by `rankingPeers()` (same columns, nothing else leaks).
- **Debtors and age of arrears** (`commercial.debtors`, needs `view_customers`): see section 7. It follows the switch. On the
  **Government (MDAs)** view it adds "Government (MDAs): who owes, by category" (`ArrearsAgeService::categorySummary()`: owed, customers owing, "no
  payment in 90 days" count and amount, average days, months of bills owed per category 620/621/622/623/624/629), with links to
  the top 20 debtors and the MDAs' collection ratio over time (Trends on the MDAs view).
- **Customer growth** (`commercial.growth`, needs `view_customers`): see section 8 (follows the switch).
- **Trends and insights** (`commercial.trends`): month on month, year to date, same month last year (once it exists), 3-month
  average and direction (within 2 % = steady), unbilled / estimated / "estimated because the meter is faulty or missing"
  shares, meter health with billing and collection, owed and credits, category mix, collection ratio over time, and (on the
  views with targets) the year-to-date efficiency and the share of the year's target (`CommercialKpiService::totalFor()`).
  Needs at least 3 uploaded months and says so ("Upload more months to see trends").
- **Uploads** (`commercial.uploads`, regional office only): upload form, progress, checks, preview by district (customers,
  billing and collection of each group) and the unmapped categories, Publish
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
  group (`?group=`). No export prints a target or an efficiency for Others. Row caps `gwl.commercial_export_max_rows` / `_pdf_max_rows`; one audit row of counts per download.

## 7. Age of arrears (`ArrearsAgeService`, the only place)

- (a) **Days since last payment**, counted to the end of the bill month (a payment after it counts as 0). Bands: paid within
  30 days, 31-60, 61-90, 91-180, over 180, never (no Last Pay Date).
- (b) **Months of bills owed** = balance owed / the account's latest non-zero monthly bill (this month's, else its latest
  earlier uploaded month's); blank when never billed.
- (c) **Months in arrears** = consecutive uploaded months, back from this one, with a balance above zero; "needs more months"
  with one uploaded month; "N or more" when the run reaches the first uploaded month.
- A district's age = balance-weighted averages of (a) (never-paid accounts left out and shown in their own band) and (b),
  and the owed amount (and accounts) in each band. Credits are shown apart.
- Lists: everyone who owes; top 20; stopped paying (paid in the previous uploaded month, nothing this month); disconnected
  and still owing. Search by account number or name (`%`/`_` are plain text), sort, page; one account's months on click.
  The definitions are printed on the screen.

## 8. Customer growth (`CustomerGrowthService`, the only place)

- **New** = an account number in this month's live upload that is in NO earlier live upload of the region.
- **Lost** = in the previous uploaded month, not in this one. **Returned** = absent last month but seen earlier (not new).
- The region's first upload is the **baseline** (no "new" figure: "needs one more month"); when a month is missing in
  between, the next month's figures include the gap (said on screen).
- Per district and per route (new/returned where the account is this month, lost where it was), the customer base (accounts
  and billed accounts), what the new customers were billed and paid and how many paid anything; a chart of new against lost;
  the list of new customers (window: this month, 3 or 6 months, this year) with first month, billed and paid so far, "new, not
  yet billed" for GH¢0.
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
| `GWL_COMMERCIAL_DISTRICT_ALIASES` | empty | `FILE NAME=ERP district name;...` |

**Operations.** After deploying the category groups: `php artisan migrate`, then `php artisan commercial:rebuild-facts`.
After deploying the monthly targets: `php artisan migrate` (creates `com_district_monthly_targets`, empty), then the RCOM of
each region enters the monthly targets on Commercial > Monthly targets.
A **queue worker** is required (the upload is read by a queued job, and a change of the category groups queues a rebuild; its timeout must allow ~30 minutes:
`php artisan queue:work --timeout=1800`), and the **scheduler** runs `commercial:prune-customers` daily at 03:50.

## 10. Acceptance check (the real July 2026 Accra West file)

Not hard-coded; use them to sanity-check the first import. Whole file: 66,829 customers, 244 routes, 5 districts, billing
GH¢14,012,298.xx, collection GH¢14,415,327.xx, volume 1,010,461 m3. Category 611 only (the first build's "Private", before the groups; collection then was Paid This Month): 59,930 customers, 236 routes,
803,582.23 m3, billing GH¢9,021,373.74, collection GH¢9,864,115.82. Private by district (m3 / billing / collection):
Amasaman 16,715.28 / 187,334.43 / 186,981.04; Darkuman/Gbawe 255,408.95 / 2,868,575.22 / 2,911,220.88; Kaneshie
146,763.00 / 1,649,919.72 / 1,897,787.84; Odorkor 175,973.00 / 1,974,886.77 / 2,230,546.29; Sowutuom 208,722.00 /
2,340,657.60 / 2,637,579.77. The upload preview shows these per district before publishing.

**Checked on 28 November 2026** against the real Accra West files on a scratch MySQL database with the ERP's own regions and
districts: July matches every figure above (no blockers, no warnings; KANESHIE and DARKUMAN/GBAWE resolve to "Kaneshie/
Awudome District" and "Darkuman/ Gbawe District"); August (66,920 customers), September (67,098) and October (67,323) also
pass with no blockers and publish in order; each 13.8 MB month is read in about 65 seconds using ~56 MB of memory. The
November file is partial (2,873 customers, 95 routes): it passes and would publish as November with those small figures, so
upload a month only once its billing is complete (a later full file replaces it).

**Checked again on 28 November 2026** against the company's August 2026 KANESHIE "Revenue Summary Report By Category - With
Grouping" (real August Accra West detail file, scratch MySQL; see section 11 for the closing balance): see the reply of that
change for the figures. Customers, volume, billing, Total Payments and the collection ratio of Private, MDAs, Others and All
match the report.

## 11. Decisions and assumptions

- **Groups (28 Nov 2026).** Private is no longer `611` only: it is the PRIVATE group of the company report (15 categories),
  so **efficiency of months already uploaded changes** (Private now holds more categories). Existing targets were kept as
  they were; the RCOM should check them against the wider Private group. Codes not listed by the Commercial team sit in
  Others (`confirmed` false) until super_admin moves them. 601 is named "Bulk Water Sales" (the company report), not
  "Vacant". 633 (Bottled Water and Drinks Sewer) was not in the list and sits in Others, unconfirmed.
- **Monthly targets (29 Nov 2026).** Targets are one monthly value per district, group and KPI for a year (the target of
  every month), entered for Private and Government (MDAs); Total = Private + Government. The old yearly table was NOT
  converted (its figures were Private + Government combined and cannot be split); it stays unread until a cleanup drops it.
  Two typed columns (`monthly_m3`, `monthly_pesewas`) instead of a single `monthly_value`, so sales stay decimal(15,3) and
  money stays integer pesewas. Everyone with `commercial.view` now reads the targets of their reach (the screen used to be
  the RCOM's only). Efficiency is shown on the Government (MDAs) view and, as the Total, on the All view.
- **Collection = Total Payments (28 Nov 2026)**, so collection and every collection ratio of a month rise by its prior-month
  and offset payments. Months read before this change keep Paid This Month only (marked partial) until uploaded again.
- **Closing balance**: the module's closing balance is the file's net `Balance Due`. In the real August file it does NOT
  equal the company report's "Closing Balance" per category (Kaneshie Private: GH¢13,271,732.33 in the file against
  GH¢14,108,734.62 in the report; the report's Opening Balance differs from the file's Previous Balance by the same kind
  of amount, in both directions per category), while customers, volume, billing and payments match exactly. The report
  probably carries balances under a different category snapshot; ask the billing team before relying on balances by category.

- Billed account = Month Total above zero; owed = balance above zero; disconnected = `DISC`, `DISN` or `DISO` (codes
  confirmed by the Commercial team).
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
  efficiency (`null` on a missing or zero target), Others never counted and the All view's Others amount; year to date on
  uploaded months only; an edit changing a past month and bumping the books; copy last year without saving; audit rows hold
  counts, never values; the read-only screen for officers and district managers; the Districts page's Private | Government |
  Total tables; rankings per group; the old `com_targets` never read; `DistrictResolver`.
- `BillingUploadTest`: the data sheet after a Document map, a route repeated in its own district (added, warned) versus
  the same code in another district (kept apart), header mapping, thousands comma, 13-digit account, sentinel dates, ESTIMATE/ESTIMATED, credits; every
  refusal (multi-month, future, wrong/unknown region, unmapped district, subtotal count and amount, duplicate account, month
  total, formula, missing subtotal, blank name) with no rows kept; replace on re-upload, identical-file warning, unique live
  key; same route code in two districts; upload reach; audit contents; the Uploads screen and the HTTP upload.
- `CommercialKpiTest`: per district and segment, efficiency per group (none on Others), YTD, previous month, gap, region target, screens,
  routes, exports and their audit rows.
- `ArrearsAndGrowthTest`: bands, months owed, months in arrears, credits, stopped paying, disconnected, customer scoping (404
  on another district's account), the debtors screen and export; new / lost / returned, baseline, gap, a replaced upload
  recomputing the next month, growth scoping.
- `CategoryGroupsTest`: every confirmed code and the unmapped default (Others, warning, "Unknown"), 609/601 Private, 620/623
  MDAs, 651/777 Others, All = the sum, a Private target never counting for Government or Others, Total Payments (paid + prev + offset) and the
  null ratio on zero billing, the category breakdown (report order, blocks, scoped to the viewer's district), the rebuild
  (MDA split of an old "others" total, partial months, totals check, idempotent, voided skipped, audit), the mapping screen
  (super_admin only, audited by code and group names, rebuilds the facts, bumps the books version, nothing deleted), the old
  `?segment` values, the MDAs view and the Overview's MDAs line and unmapped notice.
- `RankingsTrendsAndPruneTest`: `rankingPeers()` columns, ties, no-target districts, the sentence; trends with fewer and
  with 3 months, meter health; the prune command and its retention setting.
