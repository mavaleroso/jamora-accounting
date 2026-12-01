<?php

use App\Models\Entity;
use App\Models\Invoice;
use App\Support\ChartOfAccounts;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->foreignId('cost_center_id')->nullable()->after('entity_id')->constrained('cost_centers')->nullOnDelete();
            $table->string('job_slip_no', 100)->nullable()->after('bir_si_or_no')->index();
            $table->string('senior_pwd_name', 180)->nullable()->after('is_vat_exempt');
            $table->string('senior_pwd_id_no', 100)->nullable()->after('senior_pwd_name');
            $table->decimal('vatable_sales', 18, 2)->default(0)->after('subtotal');
            $table->decimal('vat_exempt_sales', 18, 2)->default(0)->after('vatable_sales');
            $table->decimal('regular_discount_total', 18, 2)->default(0)->after('discount_amount');
            $table->decimal('senior_pwd_discount_total', 18, 2)->default(0)->after('regular_discount_total');
            $table->boolean('is_opening_balance')->default(false)->after('source_id');
        });

        Schema::table('invoice_lines', function (Blueprint $table) {
            $table->string('discount_type', 30)->default('none')->after('unit_price'); // none, regular, senior_pwd, no_charge
            $table->decimal('discount_rate', 8, 4)->nullable()->after('discount_type');
            $table->string('discount_reason', 255)->nullable()->after('discount_amount');
            $table->string('vat_code', 30)->default('vatable')->after('discount_reason'); // vatable, vat_exempt
            $table->decimal('gross_sales', 18, 2)->default(0)->after('vat_code');
            $table->decimal('net_discount', 18, 2)->default(0)->after('gross_sales');
            $table->decimal('net_sales', 18, 2)->default(0)->after('net_discount');
            $table->decimal('vat_amount', 18, 2)->default(0)->after('net_sales');
            $table->decimal('unit_cost', 18, 2)->default(0)->after('amount');
        });

        Schema::create('invoice_receivables', function (Blueprint $table) {
            $table->id();
            $table->foreignId('entity_id')->constrained()->cascadeOnDelete();
            $table->foreignId('invoice_id')->constrained()->cascadeOnDelete();
            $table->foreignId('partner_id')->constrained()->restrictOnDelete();
            $table->string('role', 30)->default('patient'); // patient, payer
            $table->decimal('amount_billed', 18, 2)->default(0);
            $table->decimal('amount_paid', 18, 2)->default(0);
            $table->decimal('balance_due', 18, 2)->default(0);
            $table->string('status', 30)->default('open'); // open, partially_paid, paid, void
            $table->timestamps();

            $table->index(['entity_id', 'partner_id', 'status']);
            $table->index(['invoice_id', 'role']);
        });

        Schema::create('daily_closings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('entity_id')->constrained()->cascadeOnDelete();
            $table->foreignId('cost_center_id')->nullable()->constrained('cost_centers')->nullOnDelete();
            $table->date('closing_date');
            $table->string('report_no', 100);
            $table->decimal('cash_collected', 18, 2)->default(0);
            $table->decimal('cheque_collected', 18, 2)->default(0);
            $table->decimal('pdc_collected', 18, 2)->default(0);
            $table->decimal('card_collected', 18, 2)->default(0);
            $table->decimal('gcash_collected', 18, 2)->default(0);
            $table->decimal('bank_transfer_collected', 18, 2)->default(0);
            $table->decimal('cash_counted', 18, 2)->default(0);
            $table->decimal('short_over', 18, 2)->default(0);
            $table->string('status', 30)->default('posted'); // draft, posted, approved, void
            $table->foreignId('journal_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
            $table->foreignId('prepared_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('prepared_at')->nullable();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->unique(['entity_id', 'report_no']);
            $table->unique(['entity_id', 'cost_center_id', 'closing_date'], 'daily_closings_entity_branch_date_unique');
        });

        Schema::create('daily_closing_deposits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('daily_closing_id')->constrained('daily_closings')->cascadeOnDelete();
            $table->string('deposit_slip_no', 100);
            $table->string('source_mode', 30)->default('cash'); // cash, cheque
            $table->foreignId('bank_account_id')->constrained('bank_accounts')->restrictOnDelete();
            $table->decimal('amount', 18, 2);
            $table->foreignId('journal_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
            $table->foreignId('intercompany_journal_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('collection_receipts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('entity_id')->constrained()->cascadeOnDelete();
            $table->foreignId('cost_center_id')->nullable()->constrained('cost_centers')->nullOnDelete();
            $table->string('receipt_no', 100);
            $table->date('receipt_date');
            $table->foreignId('partner_id')->constrained('partners')->restrictOnDelete();
            $table->string('payment_method', 30); // cash, cheque, pdc, card, gcash, bank_transfer
            $table->decimal('amount_received', 18, 2);
            $table->decimal('tax_withheld', 18, 2)->default(0);
            $table->boolean('bir_2307_received')->default(false);
            $table->decimal('amount_applied', 18, 2);
            $table->string('reference', 120)->nullable();
            $table->string('cheque_bank', 120)->nullable();
            $table->date('cheque_date')->nullable();
            $table->string('cheque_status', 30)->nullable(); // on_hand, matured, deposited, cleared
            $table->foreignId('matured_journal_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
            $table->foreignId('bank_account_id')->nullable()->constrained('bank_accounts')->nullOnDelete();
            $table->foreignId('daily_closing_id')->nullable()->constrained('daily_closings')->nullOnDelete();
            $table->boolean('is_opening_balance')->default(false);
            $table->string('status', 30)->default('posted'); // posted, void
            $table->foreignId('journal_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
            $table->foreignId('received_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->unique(['entity_id', 'receipt_no']);
            $table->index(['entity_id', 'receipt_date', 'payment_method']);
            $table->index(['entity_id', 'cheque_status', 'cheque_date']);
        });

        Schema::table('invoice_payments', function (Blueprint $table) {
            $table->foreignId('collection_receipt_id')->nullable()->after('invoice_id')->constrained('collection_receipts')->nullOnDelete();
            $table->foreignId('invoice_receivable_id')->nullable()->after('collection_receipt_id')->constrained('invoice_receivables')->nullOnDelete();
            $table->foreignId('partner_id')->nullable()->after('invoice_receivable_id')->constrained('partners')->nullOnDelete();
            $table->decimal('tax_withheld', 18, 2)->default(0)->after('amount');
            $table->decimal('amount_applied', 18, 2)->default(0)->after('tax_withheld');
        });

        Schema::table('journal_entries', function (Blueprint $table) {
            $table->string('attachment_path', 500)->nullable()->after('memo');
            $table->string('attachment_name', 255)->nullable()->after('attachment_path');
        });

        // Backfill invoice_receivables for any existing invoices so aging & collection work seamlessly.
        foreach (Invoice::withTrashed()->withoutGlobalScope('entity')->get() as $invoice) {
            $status = match ($invoice->status) {
                'void' => 'void',
                'paid' => 'paid',
                'partially_paid' => 'partially_paid',
                default => 'open',
            };
            DB::table('invoice_receivables')->insert([
                'entity_id' => $invoice->entity_id,
                'invoice_id' => $invoice->id,
                'partner_id' => $invoice->partner_id,
                'role' => 'patient',
                'amount_billed' => $invoice->total_amount,
                'amount_paid' => $invoice->amount_paid,
                'balance_due' => $invoice->balance_due,
                'status' => $status,
                'created_at' => $invoice->created_at ?? now(),
                'updated_at' => $invoice->updated_at ?? now(),
            ]);
        }

        // Ensure new GL accounts exist for all entities.
        foreach (Entity::query()->get() as $entity) {
            ChartOfAccounts::ensureFor($entity);
        }
    }

    public function down(): void
    {
        Schema::table('journal_entries', function (Blueprint $table) {
            $table->dropColumn(['attachment_path', 'attachment_name']);
        });

        Schema::table('invoice_payments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('partner_id');
            $table->dropConstrainedForeignId('invoice_receivable_id');
            $table->dropConstrainedForeignId('collection_receipt_id');
            $table->dropColumn(['tax_withheld', 'amount_applied']);
        });

        Schema::dropIfExists('collection_receipts');
        Schema::dropIfExists('daily_closing_deposits');
        Schema::dropIfExists('daily_closings');
        Schema::dropIfExists('invoice_receivables');

        Schema::table('invoice_lines', function (Blueprint $table) {
            $table->dropColumn([
                'discount_type', 'discount_rate', 'discount_reason', 'vat_code',
                'gross_sales', 'net_discount', 'net_sales', 'vat_amount', 'unit_cost',
            ]);
        });

        Schema::table('invoices', function (Blueprint $table) {
            $table->dropConstrainedForeignId('cost_center_id');
            $table->dropColumn([
                'job_slip_no', 'senior_pwd_name', 'senior_pwd_id_no',
                'vatable_sales', 'vat_exempt_sales', 'regular_discount_total',
                'senior_pwd_discount_total', 'is_opening_balance',
            ]);
        });
    }
};
