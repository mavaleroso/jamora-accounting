<?php

namespace App\Http\Controllers;

use App\Services\Optical\OpticalSource;
use App\Support\EntityContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class ClinicConversionController
{
    public function __invoke(Request $request, OpticalSource $source, EntityContext $context)
    {
        abort_unless($context->current()?->code === 'JAM_OPTICUS' && $request->user()->can('journals.approve'), 403);
        $id = $request->integer('order_id');
        $o = $source->ordersById([$id])[0] ?? null;
        abort_unless($id > 0 && $o && $o['id'] == $id, 404);
        $hold = DB::table('clinic_reviews')->where('order_id', $id)->first();
        if (! $hold) {
            abort_if(($o['ownership_version'] ?? 1) == 2 || $o['is_wholesale_order'] || ! empty($o['completed_at']) || ! empty($o['si']) || ! empty($o['sales_invoices']) || ! empty($o['deleted_at']) || $o['amount_paid'] > 0, 409);
            $prices = [];
            foreach ($o['items'] as $item) {
                if (! $item['is_service']) {
                    $prices[$item['id']] = (int) round($item['gross_amount'] * 100);
                }
            }
            abort_unless($prices, 409);
            $review = ['slip' => $o['ts_no'], 'clinic' => $o['accounting_entity_code'], 'prices' => $prices, 'payable' => $o['payable_total']];
        } else {
            $review = json_decode($hold->payload, true);
        }
        if (! $request->isMethod('post')) {
            $request->session()->put('clinic_review.'.$id, $review);

            return view('clinic-review', compact('review', 'id', 'hold'));
        }
        abort_unless($request->session()->get('clinic_review.'.$id) == $review, 409);
        DB::transaction(function () use ($request, $id, $review) {
            DB::table('clinic_billing_lock')->lockForUpdate()->first();
            abort_if(DB::table('invoices')->where('optical_order_id', $id)->orWhere('job_slip_no', $review['slip'])->exists() ||
            DB::table('customer_deposits')->where('external_order_id', $id)->exists() ||
            DB::table('sync_documents')->where('source_system', 'optical')->where('source_type', 'sale')->where('source_id', $id)->exists(), 409);
            DB::table('clinic_reviews')->insertOrIgnore(['order_id' => $id, 'status' => 'hold', 'payload' => json_encode($review + ['uuid' => (string) Str::uuid(), 'reviewer' => $request->user()->id]), 'created_at' => now()]);
        });
        $row = DB::table('clinic_reviews')->where('order_id', $id)->first();
        $url = rtrim(config('optical.api_base_url'), '/').'/api/v1/accounting/orders/'.$id.'/clinic-conversion';
        Http::withToken(config('optical.api_token'))->acceptJson()->timeout(15)->post($url, json_decode($row->payload, true))->throw();
        DB::table('clinic_reviews')->where('order_id', $id)->update(['status' => 'converted']);

        return redirect('/clinic-transfers');
    }
}
