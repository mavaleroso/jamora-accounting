<?php

/*
|--------------------------------------------------------------------------
| Optical POS (optical-new) integration
|--------------------------------------------------------------------------
|
| Accounting communicates with optical-new exclusively via its authenticated HTTP API (/api/v1/accounting/*).
| Direct MySQL database connections are not used, and background/navigation syncing is disabled so optical data
| is only persisted in accounting when a Sales Invoice is explicitly posted/proceeded.
|
*/

return [
    // HTTP API connection to optical-new.
    'api_base_url' => rtrim((string) env('OPTICAL_API_BASE_URL', ''), '/'),
    'api_token' => (string) env('OPTICAL_API_TOKEN', ''),
    'api_timeout' => (int) env('OPTICAL_API_TIMEOUT', 10),

    // Time zone optical-new stores its timestamps in (its app.timezone).
    'timezone' => env('OPTICAL_TIMEZONE', 'UTC'),

    // Staff photos live in optical-new's public storage. Give the folder when both apps share a server (the file is
    // copied straight from disk); otherwise the photo is fetched from optical-new's site.
    'storage_path' => env('OPTICAL_STORAGE_PATH'),
    'public_url' => env('OPTICAL_PUBLIC_URL', 'http://optical-new.test'),

    // Navigation/background auto-sync is disabled (0) so switching pages never triggers syncs or writes data.
    'auto_refresh_seconds' => (int) env('OPTICAL_AUTO_REFRESH_SECONDS', 0),
    'auto_refresh_slow_seconds' => (int) env('OPTICAL_AUTO_REFRESH_SLOW_SECONDS', 0),
    'auto_refresh_budget_seconds' => (int) env('OPTICAL_AUTO_REFRESH_BUDGET_SECONDS', 3),
    'background_budget_seconds' => (int) env('OPTICAL_BACKGROUND_BUDGET_SECONDS', 20),

    // Stock on hand is read from the POS on each visit, and kept this many seconds so the dashboard stays quick.
    'stock_cache_seconds' => (int) env('OPTICAL_STOCK_CACHE_SECONDS', 60),

    // Whether logins copied from optical-new sign in with their optical-new password, checked against the POS's own
    // record at sign-in (nothing is copied). Off: every login signs in with the password kept here.
    'password_check' => (bool) env('OPTICAL_PASSWORD_CHECK', false),

    // Go-live date. Nothing dated earlier is booked: it belongs in the opening balances. Payments received before
    // go-live on orders still open at go-live are carried in as customer deposits against Opening Balance Equity.
    'start_date' => env('OPTICAL_SYNC_START_DATE'),

    // Sales, deposit & user sync flags: keep false so optical-new orders/payments never double-book and
    // users/employees are managed directly in jamora-accounting (deleted users/employees never reappear).
    'sync_sales' => (bool) env('OPTICAL_SYNC_SALES', false),
    'sync_deposits' => (bool) env('OPTICAL_SYNC_DEPOSITS', false),
    'sync_users' => (bool) env('OPTICAL_SYNC_USERS', false),

    // Write-back mode: when a Sales Invoice issued from an Optical POS order is confirmed in jamora-accounting,
    // reflect it back onto that existing order in optical-new's database (stamp SI no., payment status, and mark
    // its attached stock rows as is_sold) over the dedicated `optical_write` connection. Never creates new orders.
    'write_back_invoices' => (bool) env('OPTICAL_WRITE_BACK_INVOICES', true),

    // Entity that collects an order's money: wholesale orders → JAM Opticus; retail orders → the branch's clinic.
    'wholesale_entity' => 'JAM_OPTICUS',
    'branch_entities' => [
        'a.l. jamora' => 'AL_JAMORA',
        'al jamora' => 'AL_JAMORA',
        'a.jamora' => 'A_JAMORA',
        'a. jamora' => 'A_JAMORA',
    ],
    'default_branch_entity' => 'A_JAMORA',

    // Entity that sells frames, lenses, accessories and solutions, holds the inventory and books their cost.
    'product_entity' => env('OPTICAL_PRODUCT_ENTITY', 'JAM_OPTICUS'),

    // Edging and repair services belong to JAM Opticus; other service fees (exams, consultations, certification,
    // vision therapy) belong to the clinic that collected them.
    'workshop_entity' => env('OPTICAL_WORKSHOP_ENTITY', 'JAM_OPTICUS'),
    'workshop_service_keywords' => ['edging', 'repair'],

    // Order discount categories that make the sale VAT-exempt with a statutory discount (Senior Citizen, PWD).
    'vat_exempt_categories' => ['SS', 'PWD'],

    // Stock groups with this many or fewer on hand are low.
    'low_stock_threshold' => 3,

    // Users: every optical-new user is copied as a login (new logins get the Employee role) with an employee record.
    // The employer is picked from the user's optical-new role when the record is first created (first role listed
    // here wins), else the default entity; an employee is never moved afterwards.
    'user_entities' => [
        'admin' => 'JAM_OPTICUS',
        'inventory' => 'JAM_OPTICUS',
        'wholesale' => 'JAM_OPTICUS',
        'technician' => 'JAM_OPTICUS',
    ],
    'default_user_entity' => env('OPTICAL_DEFAULT_USER_ENTITY', 'A_JAMORA'),

    // Incremental reads re-read this many minutes before the saved cursor; documents are idempotent.
    'cursor_overlap_minutes' => 10,
];
