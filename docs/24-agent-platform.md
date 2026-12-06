# 24. Agent platform and the Commercial assistant

A read-only assistant inside a module. A person types a question and gets a plain-language answer built ONLY from figures
the module's own services already produce. The assistant can also prepare a report file (PDF, Word or PowerPoint) whose
figures, tables and charts the SERVER fills in. The platform is shared (`app/Services/Agent/`); Commercial is the first
module that plugs into it (`app/Services/Commercial/Agent/`).

Built on branch `feature/agent-platform` in four phases (A platform and Q&A, B forecast, C PDF reports, D Word/PowerPoint).

## 1. Rules that never bend

1. **The assistant never calculates a figure.** Every number comes from an existing service and is written by the module's
   own `Format` helpers before the model sees it (the model never converts pesewas or rounds). In a report, figures sit in
   slots the server fills; a number the model types into its text that is in no slot is flagged (`NarrativeNumberCheck`).
2. **No customer personal data reaches the model**: no name, phone, e-mail, address, account number or meter number. Customer
   rows reach report FILES only, and only for people who may already read them (section 7).
3. **No reader/CCA-level data.** None exists in the module since the old Commercial module was removed.
4. **Read-only.** No tool writes, approves, sends an SMS or changes a target. `prepare_report` only stores a preview for the
   person; the file is made when they press "Create file".
5. **Off means off**, everywhere at once and in running workers (section 3).
6. **A module's assistant uses only its own tools**; the orchestrator refuses any other name (`unknown_tool`).
7. **No prompt text, answer text, number, name or message in an audit row, log line, exception, notification or queue
   payload.** The queued job (`RunAgentTurn`) carries the run id only. The API key is never logged or put in a message.

## 2. Pieces (`app/Services/Agent/`)

| Class | Role |
| --- | --- |
| `AgentAccess` | **The only gate.** `allows(User, module)`: module registered, deploy flags, master switch, module switch, the module's use permission, module access, the module's own reach (`AgentModule::userMayUse()`). Also `mayManage()` (`agent.manage`), `setSwitch()` (locks the row, cancels working runs when turned off, one audit row), `status()`. |
| `AgentModuleRegistry` | The registered modules (`AppServiceProvider`). |
| `Contracts\AgentModule` | What a module supplies: slug, label, use permission, deploy flags, `userMayUse()`, `tools()`, prompt addendum, suggested questions, `sensitiveFields()`, `dataCategories()`, `documentSlots()`. |
| `Contracts\AgentTool` | One read-only tool: name, description, JSON schema, Laravel rules (checked again on the server), `allowedFields()` (the allowlist of its result), `run()`. |
| `AgentOrchestrator` | `ask()` stores the question and queues `RunAgentTurn(runId)`; `execute()` runs the tool loop with step, time, size and per-person rate limits, re-asking `AgentAccess` before every step; a 403/404 from a tool becomes `not_available`. |
| `AgentPayloadGuard` | Every tool result is checked against the tool's allowlist, a platform list of denied keys (account, meter, phone, e-mail, address, name...) plus the module's `sensitiveFields()`, and value patterns (e-mail, Ghana phone, 6+ digit runs). A failing result is withheld (logged with counts only). |
| `AnthropicGateway` | The only class that talks to the model API (official `anthropic-ai/sdk`). Default model `claude-sonnet-5-5`, `tool_choice` auto, optional server-side fallbacks, prompt caching. Errors become codes; the key never appears in a message. Tests bind `Tests\Support\Agent\FakeAgentGateway`. |
| `SystemPrompt` | The versioned platform prompt (`VERSION`) plus the module addendum. |
| `AgentRetention` | `agent:prune` (daily 03:40, scheduled whatever the flags): deletes conversations after `agent_retention_days`, closes runs a dead worker left, removes report files (section 7). |
| `Reports\*` | Report files (section 7). |

Tables: `agent_switches`, `agent_conversations`, `agent_messages` (text of the person and the assistant; for tool calls only
the tool name and arguments, never a result), `agent_runs` (counters only), `agent_files` (section 7).

## 3. Switches

| Level | How | Default |
| --- | --- | --- |
| Deploy flags | `GWL_AGENT_ENABLED` (the platform: routes, sidebar, screens), `GWL_COMMERCIAL_AGENT_ENABLED` (plus the module's own flag) | off |
| Master switch | `agent_switches` row `global` | off after the migration |
| Module switch | `agent_switches` row per module slug (`commercial`) | off after the migration |

- The switches are read from the database on EVERY check (no cache), so a worker never holds an old value. A missing row is off.
- Changed on **UAC > Assistant settings** (`agent.settings`, permission `agent.manage`, held by `super_admin` only; stored
  with module `uac` so `admin` cannot grant it), or by the emergency command
  `php artisan agent:switch on|off [--module=commercial] [--reason=...]` (audit row without a user).
- Every change writes one audit row (`agent_switch_on` / `agent_switch_off`: scope, actor kind, reason).
- When off: the screen shows "The assistant is switched off by an administrator." and no input; working and queued runs are
  cancelled at once and the job re-checks before every step; "Create file" and downloads are refused (403); `agent:prune`
  still runs.

## 4. Adding a module (checklist)

1. A class implementing `Contracts\AgentModule`, registered in `AppServiceProvider` (`AgentModuleRegistry`).
2. A use permission `{module}.use_agent`, seeded by a migration and the module's role seeder.
3. A deploy flag `GWL_{MODULE}_AGENT_ENABLED` in `config/gwl.php`, `.env.example` and `phpunit.xml`.
4. Tools: one class per tool, each calling ONE existing service that applies the module's own scope (out of reach = 403/404),
   returning arrays and scalars already written for people, with a tight `allowedFields()`. Never a customer's or staff
   member's personal data; add any module-specific field names to `sensitiveFields()`.
5. `dataCategories()`: a plain list of what is sent to the model (shown on the settings page and in data-protection reviews).
6. Optional report slots (`documentSlots()`, `Contracts\DocumentSlot`) with `availableTo()` for any extra permission.
7. A route for the screen (`<livewire:agent.assistant module="..." />` in the module's layout), a sidebar entry, both behind the flags.
8. Tests: reach parity with the module's screens, a sentinel scan (personal data never in request bodies, agent tables, audit,
   logs, queued payload), the guard, and switching the module off while another stays on.

## 5. The Commercial assistant

Use permission `commercial.use_agent` (super_admin, regional_commercial_manager, commercial_officer, district_manager). Reach is
exactly `CommercialScope`: a district user reads their own district, and other districts ONLY through
`RankingService::rankingPeers()` (name, actual, target, efficiency, rank).

| Tool | Service |
| --- | --- |
| `get_my_scope` | `CommercialScope`, `CommercialKpiService::context()` |
| `get_district_kpis` | `CommercialKpiService::district()` / `overview()`; with `from`, `DashboardService` |
| `get_district_comparison` | `CommercialKpiService::overview()` (region readers); `rankingPeers()` only for district users |
| `get_rankings` | `RankingService::rankingPeers()` |
| `get_trends` | `TrendService::trends()` + two `rankingPeers()` calls for rank movement |
| `get_flags` | `InsightService::forOverview()` (shared with the Overview screen) + routes needing attention |
| `get_arrears_summary` | `ArrearsAgeService` summaries and `topShare()` (needs `commercial.view_customers`; totals only) |
| `get_nrw` | `NrwService` (only when NRW is on and the person holds `commercial.view_nrw`) |
| `get_upload_status` | `BillingUploadService::statusFor()` (live months, gaps, partial collection; no invented deadline) |
| `get_forecast` | `RevenueForecastService` (section 6) |

Data sent to the model (`CommercialAgentModule::dataCategories()`): totals per district and region with targets and
efficiency; rankings of the person's own region; trends; arrears totals by district, category and days since payment and the
total of the largest debtors (never an account); NRW volumes (holders only); the indicative forecast; report outlines (titles
and row counts, never rows); which months are uploaded; region, district and category names and route codes; the questions typed.

## 6. Revenue forecast (`Services/Commercial/RevenueForecastService`, the only forecast)

- Billing and collection per group (All = Private + Government), from the facts of LIVE uploads in the person's reach.
- A least-squares line in bcmath on pesewas over at most 24 uploaded months, using real month positions: a month that was not
  uploaded is a gap, never a zero. Collection-partial months are left out of the collection fit and listed with the reason.
- Range = forecast +/- 2 x the residual RMSE (wide on purpose); every value rounded once to whole pesewas, never below 0.
- Fewer than `GWL_COMMERCIAL_FORECAST_MIN_MONTHS` (6) usable months: no forecast (`not_enough_history`, with the count).
- Every result carries the method, months used/left out/missing and **"Indicative, not a target."** Seasonality is not
  modelled in v1 (the result says so once 24 months exist).
- `php artisan commercial:forecast-backtest {region} [--district=] [--segment=private]` re-forecasts each later month from
  the months before it and prints forecast, actual, error and whether it fell inside the range.

## 7. Report files

**Flow.** The model calls `prepare_report` (offered only to a module with slots, while `GWL_AGENT_REPORTS_ENABLED` is true)
with `{title, format: pdf|docx|pptx, sections: [{heading, blocks: [{text} | {slot, arguments}]}]}`.

1. `ReportSpec` checks it: no unknown key, slot or argument; the slot's own rules (row caps included); at most 12 sections,
   10 blocks per section, 15 slots; text caps. The model's text goes through `SafeText` (plain text, control characters out,
   anything shaped like an e-mail, phone or account number replaced by "[removed]").
2. `AgentReportService::preview()` resolves every slot FOR THE PERSON (out of reach = a problem, never a widening), runs
   `NarrativeNumberCheck`, and stores an `agent_files` row: the spec ENCRYPTED, plus the outline, row counts and warnings. The
   model is told the outline and row counts only, never a slot's content. The screen shows the preview under the answer.
3. The owner presses **Create file** (`generate()`, in the request): `AgentAccess` again, the spec checked again, every slot
   resolved again with the person's permissions as they are NOW, rendered, stored on the private `local` disk under a random
   name. **One audit row** `agent_file_prepared`: module, format, slot names, row counts, whether it holds customer rows. Never
   a title, text, figure or name.
4. **Download** (`agent.files.download`): a temporary signed link ending when the file expires, owner only (404 for anyone
   else), token checked, `AgentAccess` asked (403 when switched off), **once** (the file is deleted as it is read; 410 after).
5. `agent:prune` deletes files after `GWL_AGENT_FILE_TTL_MINUTES` (60) and any file in the folder that no row owns; deleting a
   conversation deletes its files.

**Renderers.** PDF: Dompdf with the app's SVG chart drawer (`ReportChart` -> `DashboardChartSvg`). Word: PHPWord with output
escaping on. PowerPoint: an in-house PresentationML writer on `ZipArchive` (`PptxReportRenderer`; `phpoffice/phppresentation`
cannot be installed beside PhpSpreadsheet 5): a title slide, text slides, native tables (12 rows per slide) and PNG charts
(`ReportChartPng`, GD). Every chart repeats its figures as a table.

**Commercial slots** (`app/Services/Commercial/Agent/Slots/`): `kpi.cards`, `chart.billing_vs_collection`,
`chart.efficiency_by_district` (region readers only), `chart.arrears_by_age` (needs `view_customers`), `table.district_kpis`
(a district user gets their own district only), `table.routes_needing_attention`, `table.category_breakdown`,
`table.forecast`, `table.top_private_debtors` (needs `view_customers`; at most `GWL_COMMERCIAL_AGENT_DEBTOR_ROWS_MAX` rows).

**Customer details.** `commercial.view_customer_details` (super_admin, RCOM, commercial_officer, district_manager; a district
manager's reach is their own district) shows a debtor's full name and account number in a FILE. Without it the file shows
initials ("K. A.") and the last 4 digits ("••••1234"). The Debtors screen and its export are unchanged.

## 8. Settings (`config/gwl.php`, `.env.example`)

`GWL_AGENT_ENABLED`, `GWL_AGENT_MODEL`, `GWL_AGENT_API_KEY`, `GWL_AGENT_TIMEOUT_SECONDS`, `GWL_AGENT_RUN_TIMEOUT_SECONDS`,
`GWL_AGENT_MAX_STEPS`, `GWL_AGENT_MAX_INPUT_CHARS`, `GWL_AGENT_MAX_OUTPUT_TOKENS`, `GWL_AGENT_RATE_LIMIT_PER_MINUTE`,
`GWL_AGENT_RETENTION_DAYS`, `GWL_AGENT_FILE_TTL_MINUTES`, `GWL_AGENT_FALLBACKS`, `GWL_AGENT_REPORTS_ENABLED`,
`GWL_COMMERCIAL_AGENT_ENABLED`, `GWL_COMMERCIAL_AGENT_DEBTOR_ROWS_MAX`, `GWL_COMMERCIAL_FORECAST_MIN_MONTHS`.
A **queue worker** and the **scheduler** are required (both already are for Commercial uploads).

## 9. Commands

```
php artisan agent:switch on|off [--module=commercial] [--reason="..."]
php artisan agent:prune
php artisan commercial:forecast-backtest {region} [--district=ID] [--segment=private|mda|all]
```

## 10. Tests

`tests/Feature/Agent/`: `AgentSwitchesTest`, `AgentOrchestratorTest`, `AgentPayloadGuardTest`, `CommercialAgentToolsTest`
(reach parity, ranking-only peers, figures equal the services', sentinel scan, prompt injection through a district name and a
category label), `RevenueForecastTest`, `AgentReportsTest` (spec allowlist and caps, preview then file, masking, signed one-use
owner-only download, switch-off, expiry and prune, number warnings, SafeText), `AgentReportFormatsTest` (Word and PowerPoint
packages parse, masking, escaping, download). The model is always `FakeAgentGateway`; nothing reaches the API.

## 11. Manual QA (before switching it on)

1. With a real key in `.env` and the flags on, as super_admin: UAC > Assistant settings, turn the master and Commercial on.
2. As an RCOM: Commercial > Assistant, ask a suggested question; check the answer's figures against the Overview screen.
3. As a district manager: ask about another district; the answer offers only the ranking.
4. Ask for "a PDF report of July with the largest debtors"; check the preview (outline, row counts, warnings), press Create
   file, download once, open it; a second click on the link is refused. Repeat with Word and PowerPoint and open each in
   Office (the PowerPoint writer is in-house: check it opens without a repair prompt).
5. Remove `commercial.view_customer_details` from a test role: the same report shows initials and last 4 digits.
6. Switch Commercial off while an answer is being worked out: it stops, the screen shows the notice, the download link is refused.
7. `php artisan agent:switch off` from the shell; the screen shows the notice at once.
8. Check `storage/logs` and UAC > Audit Log: no question text, answer text, figure or name.
