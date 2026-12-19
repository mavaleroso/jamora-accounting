# Jamora BMS (`jamora-accounting`)

Multi-entity Philippine accounting, billing, AP, banking, payroll, and HR system for the Jamora optical clinics and wholesale entity, integrated with the Optical POS (`optical-new`).

## Stack
- **Backend:** PHP `^8.2`, Laravel 12, Laravel Fortify, Spatie Laravel Permission (`^6.25`), Maatwebsite Excel (`^3.1`), Laravel Wayfinder (`^0.1.20`)
- **Frontend:** Inertia.js v2, React 19, TypeScript (`^5.7`), Tailwind CSS v4, Radix UI, TanStack Table, Recharts, Vite 6
- **Testing & Quality:** Pest 3 (`^3.8`), Laravel Pint (`^1.18`), ESLint 9, Prettier 3

## Multi-Entity Scoping
- Current company is managed by `App\Support\EntityContext` (session key `current_entity_id`; use `runAs($entity, $fn)` or `runWithout($fn)` when crossing entities).
- Entity-owned models use `App\Models\Concerns\BelongsToEntity` (global scope `'entity'`). Use `withoutGlobalScope('entity')` only for intentional cross-entity checks (e.g., preventing an Optical POS order from being billed in two companies).
- Configured entities (`config/optical.php`):
  - `A_JAMORA` — retail clinic branch (`a.jamora`, `a. jamora`, and default branch entity)
  - `AL_JAMORA` — retail clinic branch (`a.l. jamora`, `al jamora`)
  - `JAM_OPTICUS` — wholesale, product/inventory, and workshop (`edging`, `repair`) entity

## Core Domain Rules
- **VAT & Discounts (`app/Services/Billing/InvoiceService.php`, `config/accounting.php`):**
  - Tag prices are VAT-inclusive at `12%` (`config('accounting.vat_rate')`).
  - Line discount types: `none`, `regular`, `senior_pwd` (RA 9994 / RA 10754: remove VAT first, then 20% off; VAT-exempt), `no_charge` (100% discount, amount due `0`, skips auto COGS).
  - Regular discounts above `accounting.regular_discount_approval_threshold_pct` (default `10%`) require `journals.approve` to confirm/post.
  - Split payers use `InvoiceReceivable` (patient share + payer share(s) such as PhilHealth YAKAP; must equal invoice total due).
- **Source Document Journal Approval:**
  - `ACCOUNTING_APPROVE_SOURCE_DOCUMENTS` defaults to `true` in production (source entries wait for `journals.approve`).
  - `phpunit.xml` sets it to `false` so most feature tests verify posted entries directly.
- **Optical POS (`optical-new`) Integration (`config/optical.php`):**
  - Reads via authenticated HTTP API (`/api/v1/accounting/*`); background/navigation auto-sync is disabled (`auto_refresh_seconds = 0`, `sync_sales = false`, `sync_deposits = false`, `sync_users = false`).
  - Sales invoices must be issued from an existing Optical POS order (`optical_order_id` required). On `POST /billing/invoices`, order lines, prices, pricing type, and discounts are rebuilt server-side as read-only from the POS order.
  - When `write_back_invoices` is `true`, confirming an invoice reflects SI number, payment status, and sold item status back to `optical-new` without creating new orders.

## Key Commands
- `php artisan test` — Run Pest 3 suite (uses SQLite `:memory:`)
- `vendor/bin/pint` — Format PHP code
- `npm run dev` / `npm run build` — Vite dev server / production build
- `npm run lint` / `npm run format:check` — ESLint / Prettier checks for `resources/`

## Critical Pitfalls & Conventions
- **MySQL strict mode vs. SQLite tests:** Production/local Laragon runs MySQL strict mode, while `phpunit.xml` runs SQLite `:memory:`. Never pass `''` (empty string) to decimal, integer, or nullable columns. Server-side arrays (like `$prefill['lines']` in `InvoicesController::store()`) bypass Laravel's `ConvertEmptyStringsToNull` middleware, so always normalize in service persistence layers (`is_numeric(...)` for numbers to preserve `'0'`/`0`, `filled(...)` for nullable strings).
- **Controlled React inputs:** Inertia prefill payloads (e.g., `InvoicesController::buildPrefillFromOpticalOrder()`) intentionally return `''` for string form fields such as `discount_rate`. Keep string types for the React form and normalize to `null`/numeric when persisting in services (`InvoiceService::create()`).
- **Guard against empty-string regressions in tests:** Because SQLite accepts `''` in decimal columns, assert `$model->getRawOriginal('column') === null` when testing nullable numeric persistence.

## Reference Docs
- [docs/architecture.md](docs/architecture.md) — Module map (controllers, services, frontend pages), chart of accounts codes, Optical POS routing details, and testing notes.
- [docs/JAM_Accounting_System_Process_Manual.pdf](docs/JAM_Accounting_System_Process_Manual.pdf) — Business process manual (VAT examples, discounts, split payers, PDC/daily closings, reports).
