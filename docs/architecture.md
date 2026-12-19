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
- `SystemSettings` — Owner-configurable settings (including discount approval threshold).
- `WithholdingTax` — EWT / CWT helpers.
- `Audit/AuditLogger` — Audit trail recording.
- `PermissionCatalog` — Role/permission definitions for Spatie Permission.
- `PrivateFiles`, `RichText`, `ViewMode`, `MissingValue`.

## 3. Default Chart of Accounts Codes (`config/accounting.php`)

| Code | Account | Notes |
| --- | --- | --- |
| `1000` | Cash on Hand | Default cash account |
| `1010` | Cash in Bank | Default bank account |
| `1015` | Cheques on Hand | Regular cheque receipts |
| `1016` | PDC on Hand | Post-dated cheques |
| `1020` | Card Clearing | Card settlements before bank deposit |
| `1030` | E-Wallet Clearing | GCash / e-wallet settlements |
| `1100` | Accounts Receivable | Customer / payer receivables |
| `1200` | Inventory | Stock asset (credited on COGS posting) |
| `1300` | Input VAT | Purchases / bills VAT |
| `1310` | Creditable Withholding Tax | BIR 2307 withheld by payers |
| `2100` | Output VAT | VAT collected on taxable sales |
| `3100` | Retained Earnings | Period close target |
| `4000` | Sales Revenue | VATable product sales |
| `4010` | Service Revenue | `service`, `edging`, `repair`, `eye_exam` lines |
| `4020` | Sales – VAT-Exempt | Senior/PWD & VAT-exempt sales |
| `4100` | Sales Discounts | Regular discounts (net of VAT) |
| `4110` | Senior Citizen / PWD Discounts | Statutory 20% discounts |
| `5000` | Cost of Goods Sold | Debited when product lines carry `unit_cost` (skipped for `no_charge`) |
| `6450` | Cash Short / Over | Daily closing variance |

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
