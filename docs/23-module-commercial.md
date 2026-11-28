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
| Private | Service category `611` only. Everything else is "Others". Screens open on Private; a switch offers Private / Others / All. | `Vocabulary` |
| Sales | Volume in m3, the `Consume` column | `BillingUploadService` (stored), `FactReader` (summed) |
| Billing | `Month Total` | same |
| Collection | `Paid This Month` | same |
| Billed account | Month Total above zero | `BillingUploadService::addFigures()` |
| Owed (arrears) | Balances above zero only. A negative balance is a customer credit and is **never netted**. | same, `ArrearsAgeService` |
| Meter status | `W` working, `F` faulty, `N` no meter, `U` / blank / anything else unknown | `Vocabulary::meterStatus()` |
| Bill status | `REGULAR`, `UNBILLED`; both `ESTIMATE` and `ESTIMATED` are estimated | `Vocabulary::billStatus()` |
| Account status | The billing system's codes: `ACTB` active billing, `ACTN` active non-billing, `DISC` disconnected, `DISN` disconnected non-pay, `DISO` disconnected others, `CNTL` control account, `HOLD` holding billing actions, `NFLO` no flow, `SUSP` suspended, `TRFR` transferred, `VACN` vacant account (shown as "Active, billing (ACTB)") | `Vocabulary::ACCOUNT_STATUSES`, `statusLabel()` |
| Disconnected | Status `DISC`, `DISN` or `DISO` | `Vocabulary::isDisconnected()` |
| Category names | Shown as "Domestic metered (611)" from the billing system's list; a code with no name is "Category 621" (601, 621, 622, 652 and 999 appear in the files without a name yet: add them to `Vocabulary::CATEGORIES`) | `Vocabulary::categoryLabel()` |
| "None" dates | `1900-01-01` and `2000-01-01` (stored as NULL) | `Vocabulary::isSentinelDate()` |
| Month target | Yearly target / 12 (Private only) | `CommercialKpiService` |
| Efficiency | Actual / monthly target x 100, **Private view only**. Green from 100 %, amber from 85 %, red below. No target = no efficiency (blank, never 0, never carried over from another year). | `CommercialKpiService` |
| Year to date | The months of the year uploaded so far, against annual x months uploaded / 12 | `CommercialKpiService` |
| Region target | Sum of its districts' targets, blank unless every district with figures that year has one | `CommercialKpiService::regionTarget()` |
| Collection ratio | Collection / billing ("GH¢ 103 collected for every GH¢ 100 billed"); `null` on zero billing | `CommercialKpiService` |

Money is integer **pesewas** (`Services/Commercial/Money` is the only converter); volumes are `decimal(15,3)` strings handled
with bcmath (`Volume`, `Decimal`), never floats. A spreadsheet number arrives as a PHP float and is read back as its decimal text.

## 2. Data

| Table | One row per | Notes |
| --- | --- | --- |
| `com_uploads` | uploaded file (ONE month of ONE region) | status `queued` -> `processing` -> `pending` (checked) / `failed` -> `live` -> `voided` (replaced or withdrawn); `discarded`. `live_period` = `period_month` while live, NULL otherwise; unique `(region_id, live_period)` (MySQL has no partial index). `file_hash` (sha256) warns on an identical re-upload. `checks` (blockers, warnings) and `preview` (district totals) are JSON. |
| `com_customer_months` | upload x account | district, route code, account no, account name, meter no, category, `is_private`, account status, `is_disconnected`, meter status, bill status, readings, consume, month total, previous balance, paid, adjusted, balance due, last read and pay dates. Indexes `(upload_id, district_id, account_no)`, `(account_no)`, `(upload_id, district_id, route_code)`. No phone or e-mail (the file has none). |
| `com_route_facts` | upload x district x route x segment (private / others) | accounts, billed accounts, volume, water charge, billing, collection, owed, credit, owing accounts, unbilled / estimated / estimated-on-a-faulty-meter / faulty-or-no-meter / disconnected counts |
| `com_category_facts` | upload x district x category code | the same figures (the district KPIs are summed from here) |
| `com_meter_facts` | upload x district x segment x meter status | accounts, estimated, billing, collection (meter health) |
| `com_targets` | district x year | `sales_m3` decimal, `billing_pesewas`, `collection_pesewas`; NULL = no target |

- Facts and customer rows are written ONLY by `BillingUploadService` (bulk inserts); the model hook
  (`ImmutableCommercialRow`) refuses Eloquent updates and deletes. Only the service's purges and the prune remove rows.
- An account is identified by its **account number across months**: its route or district may change; history follows it.
- A **route is ALWAYS district + 4-digit code** (`AMASAMAN 4601`): 39 codes are reused by different districts in the real
  file, and each is a different route. Every table, query, screen and export keys routes by `district_id` + `route_code`.
- Periods are stored the way Eloquent's `date` cast writes them (`Services/Commercial/Period::db()`), so plain-query inserts
  and model writes agree on SQLite (`Y-m-d 00:00:00`) and MySQL (DATE); compare with `whereDate()`.
- All ids are BIGINT (`foreignId()` matches `regions`, `districts`, `users`). Checked on MySQL 8.4: migrate, roll back, migrate.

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
  of the three KPIs (Private, one month) plus whether the row is the viewer's own district. Never routes, balances,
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
5. `CommercialBooksVersion` (per region) is bumped after every publish, void and target change; every cached payload carries
   it in its key.

**`DistrictResolver`** (the only place file names meet ERP names), among the commercial districts of the upload's region:
the alias list `GWL_COMMERCIAL_DISTRICT_ALIASES` ("FILE NAME=ERP name;..."), then the normalised name (upper case,
punctuation and slashes as spaces, a trailing "District" dropped: `DARKUMAN/GBAWE` = "Darkuman/ Gbawe District"), then one
part of a slashed ERP name (`KANESHIE` = "Kaneshie/ Awudome District"). Exactly one match is required.

## 6. Screens (Livewire, thin; every number from a service)

- **Overview** (`commercial.home`): month picker (latest uploaded month by default), Private / Others / All; three cards
  (Sales, Billing, Collection) with actual, monthly target, efficiency ring and an arrow on the previous uploaded month;
  "Districts at a glance"; "Things to look at" (`InsightService`, built from the overview payload only).
- **Districts** (`commercial.districts`): every district with figures, targets, efficiencies and collection ratio, and the
  region total. A district-confined user is redirected to their own district's page.
- **District page** (`commercial.district`): month and year-to-date KPIs, month-by-month charts (actual against target),
  routes needing attention (lowest collection ratios, customers with no billing, collection far above billing = "check late
  payments"), and the routes table (search, sort, filter): sales, billing, collection, collection ratio, share of the
  district's billing, owed. Routes have no efficiency.
- **Where you stand** (`commercial.rankings`): per KPI, Private efficiency ranking with a podium, the viewer's district
  highlighted, actual figures for every peer, ties sharing a rank, "You are 2nd of 5 on collection"; no-target districts by
  actual only. Fed only by `rankingPeers()`.
- **Debtors and age of arrears** (`commercial.debtors`, needs `view_customers`): see section 7.
- **Customer growth** (`commercial.growth`, needs `view_customers`): see section 8.
- **Trends and insights** (`commercial.trends`): month on month, year to date, same month last year (once it exists), 3-month
  average and direction (within 2 % = steady), unbilled / estimated / "estimated because the meter is faulty or missing"
  shares, meter health with billing and collection, owed and credits, category mix, collection ratio over time. Needs at
  least 3 uploaded months and says so ("Upload more months to see trends").
- **Uploads** (`commercial.uploads`, regional office only): upload form, progress, checks, preview by district, Publish
  (warns when it replaces a live month), Discard, history with who uploaded and who published, Withdraw.
- **Targets** (`commercial.targets`, RCOM): year picker; annual Private sales (m3), billing and collection (GH¢) per district;
  the region total as the sum, shown only when complete. One audit row per district changed (ids, year, field NAMES, never
  values).
- **Exports** (`commercial.export`, `/commercial/export/{report}/{format}`): Excel and PDF of the overview, district page and
  rankings (shared `TitledReportExport` / `exports.report-pdf`), Excel of the debtors and new-customer lists (also need
  `view_customers`). Row caps `gwl.commercial_export_max_rows` / `_pdf_max_rows`; one audit row of counts per download.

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

**Operations.** A **queue worker** is required (the upload is read by a queued job; its timeout must allow ~30 minutes:
`php artisan queue:work --timeout=1800`), and the **scheduler** runs `commercial:prune-customers` daily at 03:50.

## 10. Acceptance check (the real July 2026 Accra West file)

Not hard-coded; use them to sanity-check the first import. Whole file: 66,829 customers, 244 routes, 5 districts, billing
GH¢14,012,298.xx, collection GH¢14,415,327.xx, volume 1,010,461 m3. Private (611) only: 59,930 customers, 236 routes,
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

## 11. Decisions and assumptions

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
- `CommercialScopeTest`, `CommercialAccessTest`, `CommercialTargetsTest`: reach, 404/403, Head Office, grants, role location
  rules, flag on/off (app rebuilt), target maths, `DistrictResolver`.
- `BillingUploadTest`: the data sheet after a Document map, a route repeated in its own district (added, warned) versus
  the same code in another district (kept apart), header mapping, thousands comma, 13-digit account, sentinel dates, ESTIMATE/ESTIMATED, credits; every
  refusal (multi-month, future, wrong/unknown region, unmapped district, subtotal count and amount, duplicate account, month
  total, formula, missing subtotal, blank name) with no rows kept; replace on re-upload, identical-file warning, unique live
  key; same route code in two districts; upload reach; audit contents; the Uploads screen and the HTTP upload.
- `CommercialKpiTest`: per district and segment, efficiency only on Private, YTD, previous month, gap, region target, screens,
  routes, exports and their audit rows.
- `ArrearsAndGrowthTest`: bands, months owed, months in arrears, credits, stopped paying, disconnected, customer scoping (404
  on another district's account), the debtors screen and export; new / lost / returned, baseline, gap, a replaced upload
  recomputing the next month, growth scoping.
- `RankingsTrendsAndPruneTest`: `rankingPeers()` columns, ties, no-target districts, the sentence; trends with fewer and
  with 3 months, meter health; the prune command and its retention setting.
