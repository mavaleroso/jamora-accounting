<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Purges all data previously synced from optical-new so jamora-accounting starts clean
 * and only persists optical records when Sales Invoices are explicitly posted.
 */
class CleanOpticalDataCommand extends Command
{
    protected $signature = 'accounting:optical-clean {--force : Permanently delete all optical-new synced data}';

    protected $description = 'Remove all optical-new synced records from the database (dry-run unless --force is passed)';

    public function handle(): int
    {
        $opticalInvoiceIds = DB::table('invoices')
            ->where('source_system', 'optical')
            ->orWhereNotNull('optical_order_id')
            ->pluck('id')
            ->all();

        $opticalMovementIds = DB::table('inventory_movements')
            ->where('source_system', 'optical')
            ->pluck('id')
            ->all();

        $opticalDepositIds = Schema::hasColumn('customer_deposits', 'source_system')
            ? DB::table('customer_deposits')->where('source_system', 'optical')->pluck('id')->all()
            : [];

        $jeIdsFromSources = DB::table('journal_entries')
            ->where('source_system', 'optical')
            ->orWhere('source_type', 'like', 'optical%')
            ->pluck('id')
            ->all();

        $jeIdsFromDocs = DB::table('sync_documents')
            ->where('source_system', 'optical')
            ->whereNotNull('journal_entry_id')
            ->pluck('journal_entry_id')
            ->all();

        $jeIdsFromInvoices = $opticalInvoiceIds !== []
            ? DB::table('invoices')->whereIn('id', $opticalInvoiceIds)->whereNotNull('journal_entry_id')->pluck('journal_entry_id')->all()
            : [];

        $jeIdsFromMovements = $opticalMovementIds !== []
            ? DB::table('inventory_movements')->whereIn('id', $opticalMovementIds)->whereNotNull('journal_entry_id')->pluck('journal_entry_id')->all()
            : [];

        $jeIdsFromDeposits = $opticalDepositIds !== []
            ? DB::table('customer_deposits')->whereIn('id', $opticalDepositIds)->whereNotNull('journal_entry_id')->pluck('journal_entry_id')->all()
            : [];

        $allJeIds = array_values(array_unique(array_filter(array_map('intval', [
            ...$jeIdsFromSources,
            ...$jeIdsFromDocs,
            ...$jeIdsFromInvoices,
            ...$jeIdsFromMovements,
            ...$jeIdsFromDeposits,
        ]))));

        $syncRunsCount = DB::table('sync_runs')->count();
        $syncCursorsCount = DB::table('sync_cursors')->where('source_system', 'optical')->count();
        $syncDocsCount = DB::table('sync_documents')->where('source_system', 'optical')->count();
        $opticalUsersCount = DB::table('users')->whereNotNull('optical_user_id')->count();

        $opticalPartnerIds = DB::table('partners')->where('external_source', 'optical')->pluck('id')->all();
        $opticalVendorIds = DB::table('vendors')->where('external_source', 'optical')->pluck('id')->all();

        $this->table(['Table / Scope', 'Count'], [
            ['sync_runs', $syncRunsCount],
            ['sync_cursors (optical)', $syncCursorsCount],
            ['sync_documents (optical)', $syncDocsCount],
            ['inventory_movements (optical)', count($opticalMovementIds)],
            ['invoices (optical)', count($opticalInvoiceIds)],
            ['customer_deposits (optical)', count($opticalDepositIds)],
            ['journal_entries (optical / linked)', count($allJeIds)],
            ['partners (external_source = optical)', count($opticalPartnerIds)],
            ['vendors (external_source = optical)', count($opticalVendorIds)],
            ['users (optical_user_id cleared, accounts kept)', $opticalUsersCount],
        ]);

        if (! $this->option('force')) {
            $this->info('Dry run. Re-run with --force to permanently delete the records above.');

            return self::SUCCESS;
        }

        DB::transaction(function () use (
            $opticalInvoiceIds,
            $opticalMovementIds,
            $opticalDepositIds,
            $allJeIds,
            $opticalPartnerIds,
            $opticalVendorIds
        ): void {
            DB::table('sync_runs')->delete();
            DB::table('sync_cursors')->where('source_system', 'optical')->delete();
            DB::table('sync_documents')->where('source_system', 'optical')->delete();

            foreach (array_chunk($opticalMovementIds, 500) as $chunk) {
                DB::table('inventory_movements')->whereIn('id', $chunk)->delete();
            }

            $receiptIdsToCheck = [];
            foreach (array_chunk($opticalInvoiceIds, 500) as $chunk) {
                if (Schema::hasColumn('invoice_payments', 'collection_receipt_id')) {
                    $receiptIdsToCheck = [
                        ...$receiptIdsToCheck,
                        ...DB::table('invoice_payments')->whereIn('invoice_id', $chunk)->whereNotNull('collection_receipt_id')->pluck('collection_receipt_id')->all(),
                    ];
                }
                DB::table('invoice_payments')->whereIn('invoice_id', $chunk)->delete();
                DB::table('invoice_receivables')->whereIn('invoice_id', $chunk)->delete();
                DB::table('invoice_lines')->whereIn('invoice_id', $chunk)->delete();
                DB::table('invoices')->whereIn('id', $chunk)->delete();
            }

            $receiptIdsToCheck = array_values(array_unique(array_filter(array_map('intval', $receiptIdsToCheck))));
            foreach (array_chunk($receiptIdsToCheck, 500) as $chunk) {
                $stillUsed = DB::table('invoice_payments')->whereIn('collection_receipt_id', $chunk)->pluck('collection_receipt_id')->all();
                $orphanReceipts = array_values(array_diff($chunk, $stillUsed));
                if ($orphanReceipts !== []) {
                    $receiptJeIds = DB::table('collection_receipts')->whereIn('id', $orphanReceipts)->whereNotNull('journal_entry_id')->pluck('journal_entry_id')->all();
                    $allJeIds = array_values(array_unique(array_merge($allJeIds, array_map('intval', $receiptJeIds))));
                    DB::table('collection_receipts')->whereIn('id', $orphanReceipts)->delete();
                }
            }

            foreach (array_chunk($opticalDepositIds, 500) as $chunk) {
                DB::table('customer_deposits')->whereIn('id', $chunk)->delete();
            }

            foreach (array_chunk($allJeIds, 500) as $chunk) {
                DB::table('journal_entry_lines')->whereIn('journal_entry_id', $chunk)->delete();
                DB::table('journal_entries')->whereIn('id', $chunk)->delete();
            }

            foreach (array_chunk($opticalPartnerIds, 500) as $chunk) {
                $inInvoices = DB::table('invoices')->whereIn('partner_id', $chunk)->pluck('partner_id')->all();
                $inReceivables = DB::table('invoice_receivables')->whereIn('partner_id', $chunk)->pluck('partner_id')->all();
                $inDeposits = DB::table('customer_deposits')->whereIn('partner_id', $chunk)->pluck('partner_id')->all();
                $inReceipts = Schema::hasTable('collection_receipts')
                    ? DB::table('collection_receipts')->whereIn('partner_id', $chunk)->pluck('partner_id')->all()
                    : [];
                $inLines = Schema::hasColumn('journal_entry_lines', 'partner_id')
                    ? DB::table('journal_entry_lines')->whereIn('partner_id', $chunk)->pluck('partner_id')->all()
                    : [];

                $protected = array_unique(array_map('intval', [...$inInvoices, ...$inReceivables, ...$inDeposits, ...$inReceipts, ...$inLines]));
                $deletable = array_values(array_diff($chunk, $protected));

                if ($deletable !== []) {
                    DB::table('partner_balances')->whereIn('partner_id', $deletable)->delete();
                    DB::table('partners')->whereIn('id', $deletable)->delete();
                }
            }

            foreach (array_chunk($opticalVendorIds, 500) as $chunk) {
                $inBills = Schema::hasTable('bills') && Schema::hasColumn('bills', 'vendor_id')
                    ? DB::table('bills')->whereIn('vendor_id', $chunk)->pluck('vendor_id')->all()
                    : [];
                $inLines = Schema::hasColumn('journal_entry_lines', 'vendor_id')
                    ? DB::table('journal_entry_lines')->whereIn('vendor_id', $chunk)->pluck('vendor_id')->all()
                    : [];

                $protected = array_unique(array_map('intval', [...$inBills, ...$inLines]));
                $deletable = array_values(array_diff($chunk, $protected));

                if ($deletable !== []) {
                    DB::table('vendors')->whereIn('id', $deletable)->delete();
                }
            }

            DB::table('users')->whereNotNull('optical_user_id')->update(['optical_user_id' => null]);
        });

        foreach ([
            'optical.stock-summary',
            'optical.auto-check',
            'optical.auto-check-slow',
            'optical.auto-retry',
            'optical.scheduler-seen',
        ] as $key) {
            Cache::forget($key);
        }

        $this->info('All optical-new synced data has been cleaned.');

        return self::SUCCESS;
    }
}
