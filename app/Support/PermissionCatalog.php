<?php

namespace App\Support;

use App\Enums\PermissionEnum;
use App\Enums\RoleEnum;
use Illuminate\Support\Str;

/**
 * Human-readable names for permission keys and roles, used by the Roles & Permissions screen.
 * Keys not listed here (created at runtime) fall back to a label derived from the key.
 */
class PermissionCatalog
{
    /** module key => [label, description, permission prefixes] — in display order */
    public const MODULES = [
        'general' => ['Dashboard', 'Home dashboard and KPIs.', ['dashboard']],
        'ledger' => ['General Ledger', 'Chart of accounts, journal entries and accounting periods.', ['accounts', 'journals', 'periods']],
        'reports' => ['Financial Reports', 'Statements, aging and tax reports.', ['reports']],
        'billing' => ['Billing & Collections', 'Invoices, receipts and customer deposits.', ['billing']],
        'payables' => ['Payables', 'Supplier bills and payments.', ['ap']],
        'banking' => ['Banking', 'Bank accounts, transactions and reconciliation.', ['banks']],
        'integration' => ['Optical Integration', 'What is booked from the optical POS, read from its database.', ['integration']],
        'people' => ['Employee Management', 'Shifts and roster, time and attendance, leave and employees’ requests, performance reviews, and the employee portal.', ['roster', 'attendance', 'leave', 'requests', 'evaluations', 'portal']],
        'payroll' => ['Payroll', 'Pay periods, payroll runs, adjustments, benefit programs and the release of pay.', ['payroll']],
        'compliance' => ['Compliance', 'Statutory filing calendar: BIR, SSS, PhilHealth, Pag-IBIG, DOLE and LGU.', ['compliance']],
        'libraries' => ['Master Data', 'Reference lists used across modules.', ['libraries']],
        'admin' => ['Administration', 'Users, access control, system settings, audit trail and profile.', ['admin', 'settings']],
    ];

    /** permission key => [label, description] */
    public const PERMISSIONS = [
        'dashboard.view' => ['View dashboard', 'Open the home dashboard and its KPIs.'],

        'accounts.view' => ['View chart of accounts', 'Browse accounts and their balances.'],
        'accounts.manage' => ['Manage chart of accounts', 'Create, edit and deactivate accounts.'],
        'journals.view' => ['View journal entries', 'Browse journal entries and their lines.'],
        'journals.create' => ['Create journal entries', 'Draft manual journal entries.'],
        'journals.update' => ['Edit journal entries', 'Change draft or pending entries.'],
        'journals.delete' => ['Delete journal entries', 'Remove draft entries.'],
        'journals.approve' => ['Approve journal entries', 'Review manual entries and approve them onto the ledger.'],
        'journals.post' => ['Post journal entries', 'Post system-generated drafts (e.g. optical sync) to the ledger.'],
        'journals.void' => ['Void journal entries', 'Reverse posted entries.'],
        'periods.view' => ['View accounting periods', 'See fiscal years and period status.'],
        'periods.manage' => ['Manage accounting periods', 'Create fiscal years and periods.'],
        'periods.close' => ['Close periods', 'Soft- or hard-close an accounting period.'],
        'periods.reopen' => ['Reopen periods', 'Reopen a closed period for corrections.'],

        'reports.trial-balance.view' => ['Trial balance', 'Run the trial balance.'],
        'reports.general-ledger.view' => ['General ledger', 'Run the general ledger report.'],
        'reports.journal-register.view' => ['Journal register', 'Run the journal register.'],
        'reports.income-statement.view' => ['Income statement', 'Run the income statement.'],
        'reports.balance-sheet.view' => ['Balance sheet', 'Run the balance sheet.'],
        'reports.cash-flow.view' => ['Cash flow', 'Run the cash flow statement.'],
        'reports.ar-aging.view' => ['AR aging', 'Run receivables aging.'],
        'reports.ap-aging.view' => ['AP aging', 'Run payables aging.'],
        'reports.vat-summary.view' => ['VAT summary', 'Run the VAT summary.'],
        'reports.daily-sales.view' => ['Daily sales', 'Run the daily sales report.'],
        'reports.export' => ['Export reports', 'Download reports as Excel / PDF.'],

        'billing.view' => ['View billing', 'Browse invoices, receipts and deposits.'],
        'billing.manage' => ['Manage invoices', 'Create, edit and cancel invoices.'],
        'billing.collect' => ['Collect payments', 'Record receipts and apply deposits.'],

        'ap.view' => ['View payables', 'Browse supplier bills.'],
        'ap.manage' => ['Manage bills', 'Create, edit and approve supplier bills.'],
        'ap.pay' => ['Pay bills', 'Record supplier payments.'],

        'banks.view' => ['View bank accounts', 'Browse bank accounts and transactions.'],
        'banks.manage' => ['Manage bank accounts', 'Create bank accounts and record transactions.'],
        'banks.reconcile' => ['Reconcile banks', 'Perform bank reconciliations.'],

        'integration.optical.view' => ['View optical POS bookings', 'See what was booked from the optical POS and when.'],
        'integration.optical.sync' => ['Check the optical POS now', 'Book what changed in the optical POS right away, and retry documents that failed.'],
        'integration.optical.rules-manage' => ['Manage posting rules', 'Edit how optical documents map to accounts.'],

        'roster.view' => ['View rosters', 'See the weekly roster (staff without roster management see only their own schedule).'],
        'roster.manage' => ['Manage rosters', 'Set and publish shifts and rest days for the week, and copy last week’s roster. Owner only by default.'],
        'attendance.view' => ['View attendance', 'See time records and the live board (staff see only their own).'],
        'attendance.punch' => ['Clock in / out', 'Record own attendance punches and accomplishments.'],
        'attendance.manage' => [
            'Manage time records',
            'Add and correct time records, approve and reopen daily timesheets, run the daily close and set the branch geofence. '
            .'Owner only by default.',
        ],
        'leave.view' => ['View leave', 'See leave balances and leave requests.'],
        'leave.file' => ['File own requests', 'File and cancel one’s own leave, overtime, time correction and official business requests.'],
        'requests.approve' => [
            'Approve employee requests',
            'Approve or decline employees’ leave, overtime, time correction and official business requests (never one’s own). '
            .'Owner only by default.',
        ],
        'requests.manage' => [
            'Handle requests for employees',
            'File a request on an employee’s behalf, cancel an employee’s request (including leave that has started) and open '
            .'their supporting documents. Owner only by default.',
        ],
        'payroll.view' => ['View payroll', 'See payroll runs and payslips.'],
        'payroll.manage' => ['Manage payroll setup', 'Pay periods, adjustments and benefit programs.'],
        'payroll.run' => ['Run payroll', 'Compute, approve, post and release payroll.'],
        'payroll.shared-programs.manage' => ['Manage shared benefit programs', 'Edit or archive benefit programs shared by every branch.'],
        'evaluations.manage' => ['Manage performance reviews', 'Write employees’ performance reviews and share them for acknowledgement. Owner only by default.'],
        'portal.view' => ['Employee portal', 'Open own payslips, leave, attendance and shared performance reviews.'],

        'compliance.view' => ['View compliance calendar', 'See filings, due dates and proof of filing.'],
        'compliance.manage' => ['Prepare & file', 'Generate the calendar, prepare filings and record submissions.'],
        'compliance.verify' => ['Verify filings', 'Sign off filings prepared by someone else, or return them.'],

        'libraries.account-types.manage' => ['Account types', 'Maintain account types.'],
        'libraries.journals.manage' => ['Journal types', 'Maintain journal books.'],
        'libraries.cost-centers.manage' => ['Cost centers', 'Maintain cost centers.'],
        'libraries.tax-codes.manage' => ['Tax codes', 'Maintain VAT and withholding codes.'],
        'libraries.employees.manage' => ['Employee directory', 'Add and edit employee records. Owner only by default.'],
        'libraries.shifts.manage' => ['Shifts', 'Maintain the shift library: hours, unpaid break, grace period and the company default. Owner only by default.'],
        'libraries.partners.manage' => ['Partners', 'Maintain customers and patients.'],
        'libraries.vendors.manage' => ['Vendors', 'Maintain suppliers.'],

        'admin.users.manage' => ['Manage users', 'Create users, reset access and assign roles.'],
        'admin.roles-permissions.manage' => ['Manage roles & permissions', 'Change what each role can do.'],
        'admin.audit-trails.view' => ['View audit trail', 'Review the change log.'],
        'admin.system-settings.manage' => ['Manage system settings', 'Change company-wide policy, such as when overtime is counted.'],
        'settings.profile.manage' => ['Edit own profile', 'Update own profile and password.'],
    ];

    /** Permissions a role holding admin.roles-permissions.manage must keep, so nobody locks themselves out. */
    public const ADMIN_LOCKED = [
        PermissionEnum::AdminRolesPermissionsManage->value,
        PermissionEnum::AdminUsersManage->value,
    ];

    /**
     * @return array{key: string, label: string, description: string, module: string, builtin: bool}
     */
    public static function describe(string $permission): array
    {
        [$label, $description] = self::PERMISSIONS[$permission] ?? [Str::of($permission)->replace(['.', '-'], ' ')->ucfirst()->toString(), ''];

        return [
            'key' => $permission,
            'label' => $label,
            'description' => $description,
            'module' => self::moduleOf($permission),
            'builtin' => PermissionEnum::tryFrom($permission) !== null,
        ];
    }

    public static function moduleOf(string $permission): string
    {
        $prefix = Str::before($permission, '.');
        foreach (self::MODULES as $key => [, , $prefixes]) {
            if (in_array($prefix, $prefixes, true)) {
                return $key;
            }
        }

        return 'other';
    }

    /**
     * @return array<int, array{key: string, label: string, description: string}>
     */
    public static function modules(): array
    {
        $modules = collect(self::MODULES)->map(fn ($m, $key) => ['key' => $key, 'label' => $m[0], 'description' => $m[1]])->values()->all();
        $modules[] = ['key' => 'other', 'label' => 'Other', 'description' => 'Custom permission keys.'];

        return $modules;
    }

    /** Built-in roles are referenced by code: they cannot be renamed or deleted. */
    public static function isSystemRole(string $role): bool
    {
        return RoleEnum::tryFrom($role) !== null;
    }

    public static function roleDescription(string $role): ?string
    {
        return match (RoleEnum::tryFrom($role)) {
            RoleEnum::Admin => 'Executive / owner: full access. Approves and releases payroll, verifies filings, closes periods and manages users.',
            RoleEnum::Accountant => 'Runs finance, payroll, and compliance day to day: books, billing, payables, banks, payroll runs, and statutory filings. Assign Employee role alongside for self-service.',
            RoleEnum::AccountingRetainer => 'Outsourced reviewer: sees the books, reports, payroll and audit trail; drafts adjusting entries for the owner to approve and verifies filings.',
            RoleEnum::Employee => 'Self-service: own attendance, leave filings and payslips.',
            null => null,
        };
    }
}
