<?php

namespace App\Services\Optical;

use App\Models\Entity;
use App\Models\Invoice;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Reflects confirmed Sales Invoices (and subsequent payment updates) from jamora-accounting back onto the matching
 * existing order in optical-new's database over the dedicated writable `optical_write` connection.
 *
 * Never creates synthetic orders in optical-new — sales always originate in optical-new so POS sales integrity stays
 * 100% accurate. On confirm, stamps the BIR SI no. (`orders.si` + `order_sales_invoices`), updates
 * `amount_paid`/`payment_status`/`completed`/`delivered`, and ensures every physical stock unit attached to that
 * order is marked `is_sold`.
 */
class OpticalInvoiceWriter
{
    public const CONNECTION = 'optical_write';

    /** @var array<string, bool> */
    protected array $schema = [];

    public function isEnabled(): bool
    {
        return (bool) config('optical.write_back_invoices', true)
            && filled(config('database.connections.'.self::CONNECTION.'.database'));
    }

    /**
     * Reflect a confirmed Sales Invoice into optical-new. Idempotent: skips if already synced,
     * if it is an opening balance, or if the invoice originally came from optical-new sync.
     */
    public function syncInvoice(Invoice $invoice): void
    {
        if (! $this->isEnabled()) {
            return;
        }

        if ($invoice->is_opening_balance || $invoice->source_system === 'optical' || $invoice->optical_sync_status === 'synced') {
            return;
        }

        $invoice->loadMissing(['lines', 'partner', 'costCenter', 'entity']);

        try {
            $result = $this->db()->transaction(function () use ($invoice) {
                $now = now(config('optical.timezone', 'UTC'))->toDateTimeString();
                $releaseAt = $invoice->invoice_date
                    ? $invoice->invoice_date->copy()->setTime(now()->hour, now()->minute, now()->second)->toDateTimeString()
                    : $now;
                $siNo = $invoice->bir_si_or_no ?: $invoice->invoice_no;
                $entity = $invoice->entity ?? Entity::query()->find($invoice->entity_id);
                $entityCode = $entity?->code ?? 'JAM_OPTICUS';

                $existingOrder = null;
                if ($invoice->optical_order_id) {
                    $existingOrder = $this->db()->table('orders')
                        ->whereNull('deleted_at')
                        ->where('id', (int) $invoice->optical_order_id)
                        ->first();
                }

                $jobSlip = trim((string) ($invoice->job_slip_no ?? ''));
                if (! $existingOrder && $jobSlip !== '') {
                    $existingOrder = $this->db()->table('orders')
                        ->whereNull('deleted_at')
                        ->where('ts_no', $jobSlip)
                        ->orderByDesc('id')
                        ->first();
                }

                if (! $existingOrder) {
                    return null;
                }

                return $this->updateExistingOrder($existingOrder, $invoice, $entityCode, $siNo, $releaseAt, $now);
            });

            if ($result === null) {
                return;
            }

            $invoice->update([
                'optical_order_id' => $result['order_id'],
                'optical_sync_status' => $result['status'],
                'optical_sync_note' => $result['note'],
            ]);

            Cache::forget('optical.stock-summary');
        } catch (Throwable $e) {
            report($e);
            Log::warning('Optical write-back failed for invoice '.$invoice->invoice_no, [
                'invoice_id' => $invoice->id,
                'error' => $e->getMessage(),
            ]);

            $invoice->update([
                'optical_sync_status' => 'failed',
                'optical_sync_note' => mb_substr('Could not reflect in optical-new: '.$e->getMessage(), 0, 490),
            ]);
        }
    }

    /**
     * Keep `orders.amount_paid` and `orders.payment_status` in sync when payments are collected against an invoice
     * already linked to an `optical-new` order.
     */
    public function syncPaymentStatus(Invoice $invoice): void
    {
        if (! $this->isEnabled() || ! $invoice->optical_order_id) {
            return;
        }

        try {
            $now = now(config('optical.timezone', 'UTC'))->toDateTimeString();
            $this->db()->table('orders')
                ->where('id', $invoice->optical_order_id)
                ->update([
                    'amount_paid' => round((float) $invoice->amount_paid, 2),
                    'payment_status' => $this->paymentStatus($invoice),
                    'updated_at' => $now,
                ]);
        } catch (Throwable $e) {
            report($e);
            Log::warning('Optical payment status update failed for invoice '.$invoice->invoice_no, [
                'invoice_id' => $invoice->id,
                'optical_order_id' => $invoice->optical_order_id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * @return array{order_id: int, status: string, note: string}
     */
    protected function updateExistingOrder(object $order, Invoice $invoice, string $entityCode, string $siNo, string $releaseAt, string $now): array
    {
        $orderId = (int) $order->id;
        $update = [
            'amount_paid' => round((float) $invoice->amount_paid, 2),
            'payment_status' => $this->paymentStatus($invoice),
            'updated_at' => $now,
        ];

        if (empty($order->si)) {
            $update['si'] = $siNo;
        }
        if (empty($order->completed)) {
            $update['completed'] = $releaseAt;
        }
        if (empty($order->delivered)) {
            $update['delivered'] = $releaseAt;
        }

        $this->db()->table('orders')->where('id', $orderId)->update($update);
        $this->upsertSalesInvoiceRow($orderId, $entityCode, $siNo, $now);

        // Ensure every physical stock item attached to this Job Slip is marked is_sold.
        $orderItems = $this->db()->table('order_items')
            ->where('order_id', $orderId)
            ->whereNull('deleted_at')
            ->get(['products_type', 'products_id']);

        $markedCount = 0;
        foreach ($orderItems as $item) {
            $table = $this->stockTableForClass((string) $item->products_type);
            if (! $table) {
                continue;
            }
            $affected = $this->db()->table($table)
                ->where('id', (int) $item->products_id)
                ->whereNull('is_sold')
                ->update(['is_sold' => $releaseAt, 'updated_at' => $now]);
            $markedCount += $affected;
        }

        $note = "Linked to optical-new Job Slip {$order->ts_no} (Order #{$orderId}), stamped SI {$siNo}"
            .($markedCount > 0 ? ", marked {$markedCount} stock item(s) sold." : '.');

        return ['order_id' => $orderId, 'status' => 'synced', 'note' => $note];
    }

    protected function upsertSalesInvoiceRow(int $orderId, string $entityCode, string $siNo, string $now): void
    {
        if (! $this->hasTable('order_sales_invoices')) {
            return;
        }

        $exists = $this->db()->table('order_sales_invoices')
            ->where('order_id', $orderId)
            ->where('entity_code', $entityCode)
            ->first(['id']);

        if ($exists) {
            $this->db()->table('order_sales_invoices')
                ->where('id', $exists->id)
                ->update(['si_no' => $siNo, 'updated_at' => $now]);
        } else {
            $this->db()->table('order_sales_invoices')->insert([
                'order_id' => $orderId,
                'entity_code' => $entityCode,
                'si_no' => $siNo,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    protected function paymentStatus(Invoice $invoice): string
    {
        $paid = round((float) $invoice->amount_paid, 2);
        $total = round((float) $invoice->total_amount, 2);
        if ($total <= 0 || $paid >= $total - 0.004) {
            return 'paid';
        }

        return $paid > 0 ? 'partial' : 'unpaid';
    }

    protected function stockTableForClass(string $class): ?string
    {
        foreach (OpticalDatabase::STOCK as $def) {
            if ($def['class'] === $class) {
                return $def['table'];
            }
        }

        return null;
    }

    protected function db(): ConnectionInterface
    {
        return DB::connection(self::CONNECTION);
    }

    protected function hasTable(string $table): bool
    {
        return $this->schema["table:{$table}"] ??= $this->db()->getSchemaBuilder()->hasTable($table);
    }

    protected function hasColumn(string $table, string $column): bool
    {
        return $this->schema["{$table}.{$column}"] ??= $this->hasTable($table) && $this->db()->getSchemaBuilder()->hasColumn($table, $column);
    }
}
