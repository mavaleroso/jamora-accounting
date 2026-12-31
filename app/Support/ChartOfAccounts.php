<?php

namespace App\Support;

use App\Models\Account;
use App\Models\AccountType;
use App\Models\BankAccount;
use App\Models\Entity;
use App\Models\PostingRule;
use Illuminate\Support\Facades\DB;

/**
 * The standard chart of accounts and posting rules for each entity. Codes are shared by all three entities so
 * reports and integrations can find accounts by code; names are tailored to what each entity does (JAM Opticus
 * sells optical products and does edging/repair; the two clinics bill eye-care services).
 *
 * Idempotent: running it again adds whatever is missing and renames accounts still carrying an old default name,
 * but never changes an account someone has renamed.
 */
class ChartOfAccounts
{
    public const ACCOUNT_TYPES = [
        ['name' => 'Contra Assets', 'classification' => 'asset', 'normal_balance' => 'credit', 'statement' => 'BS'],
        ['name' => 'Contra Equity', 'classification' => 'equity', 'normal_balance' => 'debit', 'statement' => 'BS'],
        ['name' => 'Contra Revenue', 'classification' => 'revenue', 'normal_balance' => 'debit', 'statement' => 'IS'],
        ['name' => 'Contra Cost of Sales', 'classification' => 'expense', 'normal_balance' => 'credit', 'statement' => 'IS'],
        ['name' => 'Current Assets', 'classification' => 'asset', 'normal_balance' => 'debit', 'statement' => 'BS'],
        ['name' => 'Non-current Assets', 'classification' => 'asset', 'normal_balance' => 'debit', 'statement' => 'BS'],
        ['name' => 'Current Liabilities', 'classification' => 'liability', 'normal_balance' => 'credit', 'statement' => 'BS'],
        ['name' => 'Non-current Liabilities', 'classification' => 'liability', 'normal_balance' => 'credit', 'statement' => 'BS'],
        ['name' => 'Equity', 'classification' => 'equity', 'normal_balance' => 'credit', 'statement' => 'BS'],
        ['name' => 'Operating Revenue', 'classification' => 'revenue', 'normal_balance' => 'credit', 'statement' => 'IS'],
        ['name' => 'Other Revenue', 'classification' => 'revenue', 'normal_balance' => 'credit', 'statement' => 'IS'],
        ['name' => 'Cost of Sales', 'classification' => 'expense', 'normal_balance' => 'debit', 'statement' => 'IS'],
        ['name' => 'Operating Expenses', 'classification' => 'expense', 'normal_balance' => 'debit', 'statement' => 'IS'],
        ['name' => 'Other Expenses', 'classification' => 'expense', 'normal_balance' => 'debit', 'statement' => 'IS'],
    ];

    /** @var list<array{code: string, name: string, type: string, cash_flow_section?: string, description?: string}> */
    public const SUPPLEMENTAL = [
        ['code' => '1015', 'name' => 'Cheques on Hand', 'type' => 'Current Assets', 'cash_flow_section' => 'operating', 'description' => 'Dated cheques received from customers/payers awaiting bank deposit through daily closing.'],
        ['code' => '1209', 'name' => 'Inventory', 'type' => 'Current Assets'],
        ['code' => '1590', 'name' => 'Property and Equipment', 'type' => 'Non-current Assets', 'cash_flow_section' => 'investing'],
        ['code' => '1591', 'name' => 'Accumulated Depreciation', 'type' => 'Non-current Assets', 'description' => 'Contra asset: credit balance.'],
        ['code' => '2011', 'name' => 'Goods Received Not Billed', 'type' => 'Current Liabilities', 'cash_flow_section' => 'operating', 'description' => 'Supplier deliveries received into inventory; cleared when the supplier bill is entered.'],
        ['code' => '2214', 'name' => 'Pag-IBIG Loans Payable', 'type' => 'Current Liabilities', 'description' => 'Employee Pag-IBIG multi-purpose and calamity loan amortizations withheld for remittance.'],
        ['code' => '2215', 'name' => 'Other Payroll Deductions Payable', 'type' => 'Current Liabilities'],
        ['code' => '2223', 'name' => 'Employee Benefits Payable', 'type' => 'Current Liabilities'],
        ['code' => '4000', 'name' => 'Sales Revenue', 'type' => 'Operating Revenue'],
        ['code' => '4005', 'name' => 'Sales Revenue – Wholesale', 'type' => 'Operating Revenue'],
        ['code' => '4190', 'name' => 'Service Revenue', 'type' => 'Operating Revenue'],
        ['code' => '4090', 'name' => 'Sales Revenue – VAT-Exempt', 'type' => 'Operating Revenue', 'description' => 'VAT-exempt sales (such as Senior Citizen and PWD sales).'],
        ['code' => '5000', 'name' => 'Cost of Goods Sold', 'type' => 'Cost of Sales'],
        ['code' => '5208', 'name' => 'Employer Statutory Contributions', 'type' => 'Operating Expenses'],
        ['code' => '5304', 'name' => 'Utilities Expense', 'type' => 'Operating Expenses'],
    ];

    /**
     * Revenue names per entity. Codes stay the same so integrations and reports work across entities.
     *
     * @var array<string, array<string, string>>
     */
    public const ENTITY_NAMES = [
        'JAM_OPTICUS' => [
            '4000' => 'Product Sales – Retail',
            '4005' => 'Product Sales – Wholesale',
            '4190' => 'Service Revenue – Edging & Repair',
        ],
        'A_JAMORA' => [
            '4000' => 'Product Sales',
            '4190' => 'Clinical Services – Eye Exams & Consultations',
        ],
        'AL_JAMORA' => [
            '4000' => 'Product Sales',
            '4190' => 'Clinical Services – Pediatric & General Eye Care',
        ],
    ];

    /** Old default names that may be replaced; an account renamed to anything else is left alone. */
    public const REPLACEABLE_NAMES = ['GCash Clearing', 'Sales Revenue', 'Service Revenue'];

    /**
     * Posting rules: the debit and credit account of each automatic posting. The optical sync reads these; each
     * pair is a complete posting so it reads correctly on the posting-rules screen.
     *
     * @var list<array{event: string, name: string, debit: string, credit: string}>
     */
    public const POSTING_RULES = [
        ['event' => 'sale_product_retail_frame', 'name' => 'Retail - frame', 'debit' => '1100', 'credit' => '4010'],
        ['event' => 'sale_product_wholesale_frame', 'name' => 'Wholesale - frame', 'debit' => '1100', 'credit' => '4020'],
        ['event' => 'cogs_frame', 'name' => 'Cost of sales - frame', 'debit' => '5010', 'credit' => '1200'],
        ['event' => 'inventory_receipt_frame', 'name' => 'Stock receipt - frame', 'debit' => '1200', 'credit' => '2011'],
        ['event' => 'inventory_return_frame', 'name' => 'Supplier return - frame', 'debit' => '2011', 'credit' => '1200'],
        ['event' => 'inventory_writeoff_frame', 'name' => 'Write-off - frame', 'debit' => '5040', 'credit' => '1200'],
        ['event' => 'sale_product_retail_lens', 'name' => 'Retail - lens', 'debit' => '1100', 'credit' => '4011'],
        ['event' => 'sale_product_wholesale_lens', 'name' => 'Wholesale - lens', 'debit' => '1100', 'credit' => '4021'],
        ['event' => 'cogs_lens', 'name' => 'Cost of sales - lens', 'debit' => '5011', 'credit' => '1201'],
        ['event' => 'inventory_receipt_lens', 'name' => 'Stock receipt - lens', 'debit' => '1201', 'credit' => '2011'],
        ['event' => 'inventory_return_lens', 'name' => 'Supplier return - lens', 'debit' => '2011', 'credit' => '1201'],
        ['event' => 'inventory_writeoff_lens', 'name' => 'Write-off - lens', 'debit' => '5040', 'credit' => '1201'],
        ['event' => 'sale_product_retail_solution', 'name' => 'Retail - solution', 'debit' => '1100', 'credit' => '4012'],
        ['event' => 'sale_product_wholesale_solution', 'name' => 'Wholesale - solution', 'debit' => '1100', 'credit' => '4022'],
        ['event' => 'cogs_solution', 'name' => 'Cost of sales - solution', 'debit' => '5012', 'credit' => '1202'],
        ['event' => 'inventory_receipt_solution', 'name' => 'Stock receipt - solution', 'debit' => '1202', 'credit' => '2011'],
        ['event' => 'inventory_return_solution', 'name' => 'Supplier return - solution', 'debit' => '2011', 'credit' => '1202'],
        ['event' => 'inventory_writeoff_solution', 'name' => 'Write-off - solution', 'debit' => '5040', 'credit' => '1202'],
        ['event' => 'sale_product_retail_accessory', 'name' => 'Retail - accessory', 'debit' => '1100', 'credit' => '4013'],
        ['event' => 'sale_product_wholesale_accessory', 'name' => 'Wholesale - accessory', 'debit' => '1100', 'credit' => '4022'],
        ['event' => 'cogs_accessory', 'name' => 'Cost of sales - accessory', 'debit' => '5013', 'credit' => '1203'],
        ['event' => 'inventory_receipt_accessory', 'name' => 'Stock receipt - accessory', 'debit' => '1203', 'credit' => '2011'],
        ['event' => 'inventory_return_accessory', 'name' => 'Supplier return - accessory', 'debit' => '2011', 'credit' => '1203'],
        ['event' => 'inventory_writeoff_accessory', 'name' => 'Write-off - accessory', 'debit' => '5040', 'credit' => '1203'],
        ['event' => 'sale_pwd_discount', 'name' => 'PWD discount', 'debit' => '4301', 'credit' => '1100'],
        ['event' => 'sale_edging', 'name' => 'Edging', 'debit' => '1100', 'credit' => '4100'],
        ['event' => 'sale_repair', 'name' => 'Repair', 'debit' => '1100', 'credit' => '4101'],
        ['event' => 'sale_eye_exam', 'name' => 'Eye exam', 'debit' => '1100', 'credit' => '4200'],
        ['event' => 'sale_clinical', 'name' => 'Clinical', 'debit' => '1100', 'credit' => '4202'],
        ['event' => 'deposit_cash', 'name' => 'Cash payment received before completion', 'debit' => '1002', 'credit' => '2110'],
        ['event' => 'deposit_card', 'name' => 'Card payment received before completion', 'debit' => '1021', 'credit' => '2110'],
        ['event' => 'deposit_ewallet', 'name' => 'E-wallet payment received before completion', 'debit' => '1020', 'credit' => '2110'],
        ['event' => 'deposit_opening', 'name' => 'Deposit carried in at go-live', 'debit' => '3300', 'credit' => '2110'],
        ['event' => 'sale_product_retail', 'name' => 'Retail product sale', 'debit' => '1100', 'credit' => '4000'],
        ['event' => 'sale_product_wholesale', 'name' => 'Wholesale product sale', 'debit' => '1100', 'credit' => '4005'],
        ['event' => 'sale_service', 'name' => 'Service sale', 'debit' => '1100', 'credit' => '4190'],
        ['event' => 'sale_discount', 'name' => 'Sales discount', 'debit' => '4302', 'credit' => '1100'],
        ['event' => 'sale_senior_pwd_discount', 'name' => 'Senior citizen / PWD discount', 'debit' => '4300', 'credit' => '1100'],
        ['event' => 'output_vat', 'name' => 'Output VAT on sales', 'debit' => '1100', 'credit' => '2100'],
        ['event' => 'deposit_applied', 'name' => 'Deposit applied to the completed sale', 'debit' => '2110', 'credit' => '1100'],
        ['event' => 'intercompany_collected', 'name' => 'Deposit collected for a related entity\'s sale', 'debit' => '2110', 'credit' => '2230'],
        ['event' => 'intercompany_billed', 'name' => 'Sale settled by the collecting entity', 'debit' => '1120', 'credit' => '1100'],
        ['event' => 'cogs', 'name' => 'Cost of goods sold', 'debit' => '5000', 'credit' => '1209'],
        ['event' => 'inventory_receipt', 'name' => 'Supplier delivery received', 'debit' => '1209', 'credit' => '2011'],
        ['event' => 'inventory_return', 'name' => 'Stock returned to supplier', 'debit' => '2011', 'credit' => '1209'],
        ['event' => 'inventory_writeoff', 'name' => 'Defective / expired stock written off', 'debit' => '5040', 'credit' => '1209'],
    ];

    /** Rules from the database-driven sync that the API sync no longer uses. */
    public const RETIRED_RULES = ['ar', 'sales_revenue', 'sales_discount', 'collection_cash', 'collection_card', 'purchase_inventory'];

    /**
     * @return array<string, AccountType>
     */
    public static function accountTypes(): array
    {
        $types = [];
        foreach (self::ACCOUNT_TYPES as $type) {
            $types[$type['name']] = AccountType::query()->firstOrCreate(['name' => $type['name']], $type);
        }

        return $types;
    }

    public static function ensureFor(Entity $entity): void
    {
        $types = self::accountTypes();
        $names = self::ENTITY_NAMES[$entity->code] ?? [];

        foreach ([...WorkbookChart::definitions($entity->code), ...self::SUPPLEMENTAL] as $definition) {
            $name = $names[$definition['code']] ?? $definition['name'];

            $account = Account::withoutGlobalScope('entity')->firstOrCreate(
                ['entity_id' => $entity->id, 'code' => $definition['code']],
                [
                    'name' => $name,
                    'account_type_id' => $types[$definition['type']]->id,
                    'is_postable' => true,
                    'is_active' => $definition['active'] ?? true,
                    'cash_flow_section' => $definition['cash_flow_section'] ?? null,
                    'description' => $definition['description'] ?? null,
                ]
            );

            if ($account->name !== $name && in_array($account->name, self::REPLACEABLE_NAMES, true)) {
                $account->update(['name' => $name, 'description' => $account->description ?? ($definition['description'] ?? null)]);
            }
        }

        self::ensurePostingRules($entity);
    }

    public static function ensurePostingRules(Entity $entity): void
    {
        $accounts = Account::withoutGlobalScope('entity')
            ->where('entity_id', $entity->id)
            ->pluck('id', 'code');

        PostingRule::withoutGlobalScope('entity')
            ->where('entity_id', $entity->id)
            ->whereIn('event', self::RETIRED_RULES)
            ->delete();

        foreach (self::POSTING_RULES as $order => $rule) {
            $debitId = $accounts[$rule['debit']] ?? null;
            $creditId = $accounts[$rule['credit']] ?? null;
            if (! $debitId || ! $creditId) {
                continue;
            }

            $existing = PostingRule::withoutGlobalScope('entity')
                ->where('entity_id', $entity->id)
                ->where('event', $rule['event'])
                ->first();

            if ($existing) {
                // Keep accounts someone remapped on the posting-rules screen; refresh the label and order.
                $existing->update(['name' => $rule['name'], 'sort_order' => ($order + 1) * 10]);

                continue;
            }

            PostingRule::withoutGlobalScope('entity')->create([
                'entity_id' => $entity->id,
                'event' => $rule['event'],
                'name' => $rule['name'],
                'debit_account_id' => $debitId,
                'credit_account_id' => $creditId,
                'is_active' => true,
                'sort_order' => ($order + 1) * 10,
            ]);
        }
    }

    /**
     * A company's own Cash in Bank sub-account (1011, 1012, …) for a bank account, in that company's chart: the one
     * already linked, else a new one. Each company sharing an account has its own; linking one to a company shares the
     * account with it. $entityId defaults to the account's holder, whose ledger may also be picked on the account.
     */
    public static function ensureBankLedger(BankAccount $bank, ?int $entityId = null): Account
    {
        $entityId ??= (int) $bank->entity_id;
        $isHolder = $entityId === (int) $bank->entity_id;
        $link = DB::table('bank_account_entity')->where('bank_account_id', $bank->id)->where('entity_id', $entityId)->first();

        $ledgerId = $isHolder ? ($bank->gl_account_id ?: $link?->gl_account_id) : $link?->gl_account_id;
        $account = $ledgerId ? Account::withoutGlobalScope('entity')->where('entity_id', $entityId)->find($ledgerId) : null;

        if (! $account && preg_match('/^BANK([1-5])$/', $bank->code, $match)) {
            $account = Account::withoutGlobalScope('entity')->where('entity_id', $entityId)
                ->where('is_active', true)->where('code', $match[1] === '5' ? '1010' : '101'.$match[1])->first();
        }

        if (! $account) {
            $parent = Account::withoutGlobalScope('entity')->where('entity_id', $entityId)->where('code', '1010')->where('is_active', true)->first();
            $taken = Account::withTrashed()->withoutGlobalScope('entity')->where('entity_id', $entityId)->pluck('code')->all();

            $code = collect(range(1016, 1019))->map(fn (int $c) => (string) $c)->first(fn (string $c) => ! in_array($c, $taken, true))
                ?? '1010-'.$bank->id;

            $account = Account::withoutGlobalScope('entity')->create([
                'entity_id' => $entityId,
                'code' => $code,
                'name' => 'Cash in Bank – '.trim($bank->bank_name.' '.$bank->name),
                'account_type_id' => $parent?->account_type_id ?? self::accountTypes()['Current Assets']->id,
                'parent_id' => $parent?->id,
                'is_postable' => true,
                'is_active' => true,
                'cash_flow_section' => 'operating',
                'description' => $bank->account_number ? 'Account no. '.$bank->account_number : null,
            ]);
        }

        if (! $link) {
            DB::table('bank_account_entity')->insert(['bank_account_id' => $bank->id, 'entity_id' => $entityId, 'gl_account_id' => $account->id, 'created_at' => now(), 'updated_at' => now()]);
        } elseif ((int) $link->gl_account_id !== $account->id) {
            DB::table('bank_account_entity')->where('id', $link->id)->update(['gl_account_id' => $account->id, 'updated_at' => now()]);
        }
        if ($isHolder && (int) $bank->gl_account_id !== $account->id) {
            $bank->forceFill(['gl_account_id' => $account->id])->saveQuietly();
        }

        return $account;
    }
}
