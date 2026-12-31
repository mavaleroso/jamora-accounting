# Architecture Reference — Jamora BMS (`jamora-accounting`)

This document complements [../AGENTS.md](../AGENTS.md) with a detailed module map, chart of accounts reference, Optical POS routing rules, and testing notes.

## 1. Module Map

| Module | Controllers (`app/Http/Controllers/`) | Services (`app/Services/`) | Frontend (`resources/js/pages/`) |
| --- | --- | --- | --- |
| **Accounting** | `Accounting/`: `AccountsController`, `CashBankTransactionsController`, `DailyClosingsController`, `DashboardController`, `GeneralLedgerController`, `JournalEntriesController`, `OpeningBalancesController`, `PeriodsController` | `Accounting/`: `CashMovementService`, `DailyClosingService`, `FinancialStatementService`, `JournalPostingService`, `LedgerService`, `PeriodCloseService`, `TrialBalanceService` | `accounting/` |
| **Billing (AR)** | `Billing/`: `InvoicesController`, `CollectionsController`, `DepositsController` | `Billing/`: `InvoiceService`, `CollectionReceiptService` | `billing/` |
| **Accounts Payable (AP)** | `Ap/`: `BillsController` | `Ap/`: `BillService` | `ap/` |
| **Banks** | `Banks/`: `BankAccountsController`, `ReconciliationsController` | (uses `Accounting\CashMovementService`) | `banks/` |
| **Reports** | `Reports/`: `TrialBalanceController`, `IncomeStatementController`, `BalanceSheetController`, `CashFlowController`, `ArAgingController`, `ApAgingController`, `JournalRegisterController`, `OperationalReportsController` | `Reports/`: `AgingReportService`, `OperationalReportService` | `reports/` |
| **Payroll** | `Payroll/`: `DtrController`, `PayrollPeriodsController`, `PayrollRunsController` | `Payroll/`: `CsvAttendanceImporter`, `PayrollCalculator`, `PayrollService`, `PayslipPresenter` | `payroll/` |
| **Employee Management (HR / People)** | `EmployeeManagement/`: `AttendanceController`, `BenefitsAdministrationController`, `ComplianceController`, `EmployeeDashboardController`, `EmployeePortalController`, `EmployeeRequestsController`, `LeaveManagementController`, `MyPayController`, `PeopleReportsController`, `PerformanceEvaluationsController`, `ShiftRosterController` | `People/`: `AttendanceCalculator`, `AttendanceRequestService`, `BenefitCalculator`, `BenefitReview`, `ComplianceCalendar`, `EmployeeRequestFeed`, `EmployeeResolver`, `LeaveService`, `PeopleAnalytics`, `TeamBoard`, `WorkSchedule` | `employee-management/` |
| **Integration (Optical POS & Inventory)** | `Integration/`: `OpticalSyncController`, `InventoryIntegrationController` | `Optical/`: `OpticalApiClient`, `OpticalDatabase`, `OpticalDepositSync`, `OpticalDocuments`, `OpticalInvoiceWriter`, `OpticalLedger`, `OpticalRouter`, `OpticalSaleSync`, `OpticalSource`, `OpticalStock`, `OpticalStockSync`, `OpticalSyncService`, `OpticalUserSync` | `integration/` |
| **Libraries** | `Libraries/`: `AccountTypesController`, `CostCentersController`, `DepartmentsController`, `EmployeeOverviewController`, `EmployeesController`, `JournalsController`, `PartnersController`, `PositionsController`, `ShiftsController`, `TaxCodesController`, `VendorsController` | — | `libraries/` |
| **Admin & Settings** | `Admin/`: `AuditTrailsController`, `PermissionsController`, `RolesController`, `SystemSettingsController`, `UsersController`; `Settings/`: `PasswordController`, `ProfileController` | `Admin/`: `UserService`; Support: `AuditLogger`, `SystemSettings`, `PermissionCatalog` | `admin/`, `settings/` |

Top-level controllers: `EntitiesController`, `OverviewController`, `ViewModeController`.
Routes: `routes/web.php`, `routes/settings.php`, `routes/console.php`.

## 2. Support Classes (`app/Support/`)
- `EntityContext` — Current company resolution (`SESSION_KEY = 'current_entity_id'`), `runAs()`, `runWithout()`.
- `ChartOfAccounts` — Chart of accounts helpers/setup.
- `SystemSettings` — Owner-configurable settings. Checkout discounts require no separate approval. Source journal approval remains independent.
- `WithholdingTax` — EWT / CWT helpers.
- `Audit/AuditLogger` — Audit trail recording.
- `PermissionCatalog` — Role/permission definitions for Spatie Permission.
- `PrivateFiles`, `RichText`, `ViewMode`, `MissingValue`.

## 3. Chart of accounts

The workbook rows in [jam-opticus.csv](../resources/jam-opticus.csv) define the 127 numbered accounts, normal balances, default entity use, QBO details and report memberships. WorkbookChart translates the rows into system types. ChartOfAccounts adds 15 supplemental ledgers for legacy totals and processing needs, including cheques on hand, unmatched deliveries, and payroll accruals. Clinics also use the retail and COGS accounts for stock received from JAM. The chart page shows report mappings. See [the cutover guide](workbook-cutover.md) for conversion and validation.

| Codes | Purpose |
| --- | --- |
| 1001, 1002 | Petty cash and undeposited collections |
| 1010, 1011–1014, 1015 | AL bank, four shared banks, cheques on hand |
| 1020, 1021, 1022, 1023 | E-wallet, card, post-dated cheques, funds in transit |
| 1100, 1120 | Trade receivables and due from related entities |
| 1200–1203, 1204, 1209 | Product inventory, workshop supplies, unclassified inventory |
| 1310, 1320 | Input VAT and creditable withholding tax |
| 2000, 2011, 2100, 2110, 2230 | Trade payables, unmatched deliveries, output VAT, deposits, due to related entities |
| 3200, 3300 | Retained earnings and opening balance equity |
| 4010–4013, 4020–4022 | Retail and wholesale merchandise |
| 4100, 4101, 4200–4202 | Edging, repair, clinical fees |
| 4300, 4301, 4302 | Senior, PWD and regular discounts |
| 5010–5013, 5040 | Merchandise cost and stock write-offs |
| 4440, 5490 | Cash overage and shortage |

## 4. Optical POS Integration (`config/optical.php`)
- **Transport:** Authenticated HTTP API (`/api/v1/accounting/*`) configured via `OPTICAL_API_BASE_URL`, `OPTICAL_API_TOKEN`, and `OPTICAL_API_TIMEOUT`.
- **Sync defaults:** Auto-refresh (`OPTICAL_AUTO_REFRESH_SECONDS = 0`) and sync flags (`sync_sales`, `sync_deposits`, `sync_users`) default to `false` to prevent double-booking and resurrecting deleted users/employees.
- **Entity routing:**
  - `wholesale_entity`: `JAM_OPTICUS`
  - `product_entity`: `JAM_OPTICUS`
  - `workshop_entity`: `JAM_OPTICUS` (keywords: `edging`, `repair`)
  - `branch_entities`: `a.l. jamora` / `al jamora` → `AL_JAMORA`; `a.jamora` / `a. jamora` → `A_JAMORA`
  - `default_branch_entity`: `A_JAMORA`
- **VAT-exempt categories:** `['SS', 'PWD']`
- **Order-to-Invoice flow:**
  1. Unbilled POS orders appear in the Ready-to-Bill queue scoped by company.
  2. `InvoicesController::buildPrefillFromOpticalOrder()` maps the order to Inertia form props (string fields like `discount_rate` are `''` for controlled React inputs).
  3. On `POST /billing/invoices`, `InvoicesController::store()` rebuilds `$lines` server-side from the POS order (bypassing `ConvertEmptyStringsToNull`), so `InvoiceService::create()` explicitly normalizes numeric/nullable fields (`is_numeric(...)` / `filled(...)`) before calling `InvoiceLine::query()->create()`.
  4. Cross-company duplicate billing is blocked using `Invoice::query()->withoutGlobalScope('entity')`.
  5. When `write_back_invoices` is `true`, confirming an invoice updates the existing POS order (SI number, payment status, `is_sold` flags) without creating new orders.

## 5. Testing Environment & Known Notes
- **Test runner:** Pest 3 (`php artisan test`).
- **`phpunit.xml` overrides:**
  - `DB_CONNECTION=sqlite`, `DB_DATABASE=:memory:`
  - `ACCOUNTING_APPROVE_SOURCE_DOCUMENTS=false`
  - `OPTICAL_AUTO_REFRESH_SECONDS=0`, `OPTICAL_STOCK_CACHE_SECONDS=0`, `OPTICAL_DB_DATABASE=""`
  - `DUE_TASKS_ON_VISITS=false`, `ATTENDANCE_GEOFENCE_ENABLED=true`
- **MySQL strict mode caveat:** SQLite tests allow `''` in decimal columns, whereas MySQL strict mode rejects it with `SQLSTATE[HY000]: 1366`. Check raw attributes with `$model->getRawOriginal('...')` in regression tests.
- **Known pre-existing issue:** `tests/Feature/OpticalDatabaseTest.php` currently fails via `tests/Support/OpticalPos.php:28` (`Undefined constant App\Services\Optical\OpticalInvoiceWriter::CONNECTION`).
