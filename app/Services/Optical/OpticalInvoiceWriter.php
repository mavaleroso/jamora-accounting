<?php

namespace App\Services\Optical;

use App\Models\Entity;
use App\Models\Invoice;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Reflects confirmed Sales Invoices (and subsequent payment updates) from jamora-accounting back onto the matching
 * existing order in optical-new via its authenticated HTTP API (/api/v1/accounting/orders/{id}/*).
 *
 * Never creates synthetic orders in optical-new — sales always originate in optical-new so POS sales integrity stays
 * 100% accurate. On confirm, optical-new stamps the BIR SI no., updates amount_paid/payment_status/completed/delivered,
 * and marks attached physical stock rows as is_sold.
 */
class OpticalInvoiceWriter
{
    public function __construct(
        protected OpticalSource $source,
    ) {}

    public function isEnabled(): bool
    {
        return (bool) config('optical.write_back_invoices', true)
            && filled(config('optical.api_base_url'))
            && filled(config('optical.api_token'));
    }

    /**
     * Reflect a confirmed Sales Invoice into optical-new via API. Idempotent: skips if already synced,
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

        $invoice->loadMissing(['entity']);

        try {
            $orderId = $invoice->optical_order_id ? (int) $invoice->optical_order_id : null;
            $jobSlip = trim((string) ($invoice->job_slip_no ?? ''));

            if (! $orderId && $jobSlip !== '') {
                $matched = $this->source->findOrderBySlip($jobSlip);
                $orderId = isset($matched['id']) ? (int) $matched['id'] : null;
            }

            if (! $orderId) {
                return;
            }

            $releaseAt = $invoice->invoice_date
                ? $invoice->invoice_date->copy()->setTime(now()->hour, now()->minute, now()->second)->toDateTimeString()
                : now(config('optical.timezone', 'UTC'))->toDateTimeString();
            $siNo = $invoice->bir_si_or_no ?: $invoice->invoice_no;
            $entity = $invoice->entity ?? Entity::query()->find($invoice->entity_id);
            $entityCode = $entity?->code ?? 'JAM_OPTICUS';

            $response = $this->client()->post("orders/{$orderId}/invoice", [
                'entity_code' => $entityCode,
                'si_no' => $siNo,
                'amount_paid' => round((float) $invoice->amount_paid, 2),
                'payment_status' => $this->paymentStatus($invoice),
                'release_at' => $releaseAt, 'clinic_revision' => $invoice->clinic_revision,
            ]);

            if (! $response->successful()) {
                throw new \RuntimeException('HTTP '.$response->status().': '.($response->json('message') ?? $response->body()));
            }

            $data = (array) $response->json('data', []);

            $invoice->update([
                'optical_order_id' => (int) ($data['order_id'] ?? $orderId),
                'optical_sync_status' => 'synced',
                'optical_sync_note' => (string) ($data['note'] ?? "Linked to optical-new Order #{$orderId}, stamped SI {$siNo}."),
            ]);

            Cache::forget('optical.stock-summary');
        } catch (Throwable $e) {
            report($e);
            Log::warning('Optical API write-back failed for invoice '.$invoice->invoice_no, [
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
     * Keep `orders.amount_paid` and `orders.payment_status` in sync via API when payments are collected against an invoice
     * already linked to an `optical-new` order.
     */
    public function syncPaymentStatus(Invoice $invoice): void
    {
        if (! $this->isEnabled() || ! $invoice->optical_order_id) {
            return;
        }

        try {
            $response = $this->client()->patch("orders/{$invoice->optical_order_id}/payment-status", [
                'amount_paid' => round((float) $invoice->amount_paid, 2),
                'payment_status' => $this->paymentStatus($invoice),
            ]);

            if (! $response->successful()) {
                Log::warning('Optical API payment status update failed for invoice '.$invoice->invoice_no, [
                    'invoice_id' => $invoice->id,
                    'optical_order_id' => $invoice->optical_order_id,
                    'status' => $response->status(),
                ]);
            }
        } catch (Throwable $e) {
            report($e);
            Log::warning('Optical API payment status update failed for invoice '.$invoice->invoice_no, [
                'invoice_id' => $invoice->id,
                'optical_order_id' => $invoice->optical_order_id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    protected function client(): PendingRequest
    {
        $baseUrl = rtrim((string) config('optical.api_base_url'), '/');

        return Http::baseUrl($baseUrl.'/api/v1/accounting')
            ->withToken((string) config('optical.api_token'))
            ->acceptJson()
            ->timeout((int) config('optical.api_timeout', 10));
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
}
