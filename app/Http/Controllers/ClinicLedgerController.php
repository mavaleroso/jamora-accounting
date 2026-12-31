<?php

namespace App\Http\Controllers;

use App\Models\BankAccount;
use App\Models\Entity;
use App\Services\Optical\ClinicImport;
use App\Services\Optical\ClinicReconciliation;
use App\Support\EntityContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

class ClinicLedgerController
{
    public function __invoke(Request $r)
    {
        $clinics = ['A_JAMORA' => 'A. Jamora', 'AL_JAMORA' => 'A.L. Jamora'];
        $current = app(EntityContext::class)->current()?->code;
        if ($current !== 'JAM_OPTICUS') {
            $clinics = array_intersect_key($clinics, [$current => true]);
        }
        $canPost = $r->user()->can('journals.approve') && $r->user()->can('clinic.post');
        abort_unless($clinics, 403);
        $r->validate(['clinic' => 'nullable|string', 'from' => 'nullable|date_format:Y-m-d', 'to' => 'nullable|date_format:Y-m-d'.($r->filled('from') ? '|after_or_equal:from' : ''), 'slip' => 'nullable|string|max:80']);
        $selected = $r->input('clinic') ?: array_key_first($clinics);
        abort_unless(isset($clinics[$selected]), 403);
        $filters = $r->only('from', 'to', 'slip');
        $legacy = DB::table('clinic_order_history')->where('clinic', $selected)
            ->whereNotIn('order_id', DB::table('clinic_documents')->select('order_id'))
            ->when($r->filled('from'), fn ($q) => $q->whereDate('ordered_at', '>=', $r->input('from')))
            ->when($r->filled('to'), fn ($q) => $q->whereDate('ordered_at', '<=', $r->input('to')))
            ->when($r->filled('slip'), fn ($q) => $q->where('slip', 'like', '%'.$r->input('slip').'%'));
        $historySummary = (clone $legacy)->selectRaw('count(*) as orders, coalesce(sum(released), 0) as released, coalesce(sum(units), 0) as units, count(value_cents) as valued, max(captured_at) as captured')->first();
        $legacy->orderByDesc('ordered_at')->orderByDesc('order_id');
        if ($r->boolean('history_csv')) {
            return response()->streamDownload(function () use ($legacy, $selected) {
                $out = fopen('php://output', 'w');
                fputcsv($out, ['From', 'To', 'Order date', 'Slip', 'Inventory released', 'Stock', 'Code', 'Quantity', 'Preorder', 'Repeated stock ID', 'Estimated line PHP', 'Snapshot']);
                $safe = static fn ($value) => preg_match('/^[=+@\\s-]/', (string) $value) ? "'".$value : $value;
                foreach ($legacy->cursor() as $row) {
                    foreach (json_decode($row->items, true, flags: JSON_THROW_ON_ERROR) as $item) {
                        fputcsv($out, ['JAM_OPTICUS', $selected, $row->ordered_at, $safe($row->slip), $row->released ? 'Yes' : 'Unconfirmed', $safe($item['stock']), $safe($item['code']), $item['quantity'], (int) $item['preorder'], (int) $item['shared'], $item['value'] === null ? '' : $item['value'] / 100, $row->captured_at]);
                    }
                }
                fclose($out);
            }, 'order-history-'.$selected.'.csv', ['Content-Type' => 'text/csv']);
        }
        $historyRows = $legacy->paginate(10, ['*'], 'history_page')->withQueryString()->through(function ($row) {
            $row->items = json_decode($row->items, true, flags: JSON_THROW_ON_ERROR);

            return $row;
        });
        $routeEnabled = in_array($selected, config('clinic.approved'), true);
        $canPost = $canPost && $routeEnabled;
        $jam = $current === 'JAM_OPTICUS';
        $approve = $jam && $canPost;
        $canConvert = $jam && $r->user()->can('journals.approve') && $r->user()->can('clinic.convert');
        $enabled = config('clinic.sync');
        $snapshot = $selected === 'A_JAMORA' ? app(ClinicImport::class)->pendingValuation() : [];
        $valuationOffline = $snapshot['offline'] ?? false;
        $pendingValuation = collect($snapshot['items'] ?? [])->where('clinic', $selected)->values();
        $valuationAsOf = $snapshot['as_of'] ?? null;
        $q = DB::table('clinic_documents')->where('clinic', $selected);
        foreach (['from' => '>=', 'to' => '<='] as $key => $op) {
            if ($r->filled($key)) {
                $q->whereDate('created_at', $op, $r->$key);
            }
        }
        if ($r->filled('slip')) {
            $q->where('slip', 'like', '%'.$r->slip.'%');
        }
        $history = DB::table('clinic_inbox')->whereIn('transfer', (clone $q)->select('uuid'))->orderBy('cursor');
        if ($r->boolean('export')) {
            return response()->streamDownload(function () use ($history) {
                $f = fopen('php://output', 'w');
                fputcsv($f, ['Clinic', 'Slip', 'Reference', 'Date', 'Stock', 'Code', 'Quantity', 'Transfer unit value', 'Change', 'Status', 'Actor', 'Wholesale document']);
                foreach ($history->cursor() as $event) {
                    $e = json_decode($event->payload, true);
                    foreach ($e['lines'] as $line) {
                        $safe = static fn ($s) => preg_match('/^[=+@\\s-]/', (string) $s) ? "'".$s : $s;
                        fputcsv($f, [$e['clinic'], $safe($e['slip']), 'CT-'.$event->cursor, $e['occurred_at'], $safe($line['stock'] ?? ''), $safe($line['code'] ?? ''), $line['quantity'], $line['unit_cents'] / 100, $line['quantity'] * $line['unit_cents'] / 100, $event->status, $e['actor'] ?? '', $safe($event->wholesale_reference ?? '')]);
                    }
                }
                fclose($f);
            }, 'merchandise-'.$selected.'.csv', ['Content-Type' => 'text/csv']);
        }
        $issued = $returned = $units = 0;
        foreach ($history->cursor() as $event) {
            foreach (json_decode($event->payload, true)['lines'] as $line) {
                $units += $line['quantity'];
                if ($line['quantity'] > 0) {
                    $issued += $line['unit_cents'];
                } else {
                    $returned += $line['unit_cents'];
                }
            }
        }
        $totals = ['Issued' => $issued, 'Returned' => $returned, 'Transferred' => 0, 'Pending' => 0, 'Settled' => 0, 'Outstanding' => 0, 'Credit' => 0];
        foreach ((clone $q)->cursor() as $row) {
            [$posted,$paid] = $this->amounts($row);
            $totals['Transferred'] += $row->total_cents;
            $totals['Pending'] += $row->total_cents - $posted;
            $totals['Settled'] += $paid;
            $totals['Outstanding'] += max(0, $posted - $paid);
            $totals['Credit'] += max(0, $paid - $posted);
        }
        $rows = $q->orderByDesc('created_at')->orderBy('uuid')->paginate(25)->withQueryString();
        $events = DB::table('clinic_inbox')->whereIn('transfer', $rows->pluck('uuid'))->orderBy('revision')->get()->groupBy('transfer');
        $rows->through(function ($row) use ($events, $canPost, $jam) {
            [$posted, $paid] = $this->amounts($row);
            $history = collect($events->get($row->uuid, []))->map(function ($event) use ($canPost, $jam) {
                $e = json_decode($event->payload, true);
                $lines = [];
                foreach ($e['lines'] as $line) {
                    $lines[] = [
                        'stock' => $line['stock'] ?? '', 'code' => $line['code'] ?? '', 'id' => $line['line_uuid'],
                        'quantity' => $line['quantity'], 'price' => $line['unit_cents'],
                        'cost' => $canPost ? ($line['cost_cents'] ?? null) : null,
                    ];
                }

                return [
                    'uuid' => $event->uuid, 'reference' => 'CT-'.$event->cursor, 'status' => $event->status,
                    'date' => $e['occurred_at'], 'actor' => $e['actor'] ?? $e['conversion_reviewer'] ?? null,
                    'delta' => $e['delta_cents'], 'reason' => $e['return_reason'] ?? null, 'lines' => $lines,
                    'review' => $e['clinic'] === 'A_JAMORA', 'document' => $event->wholesale_reference,
                    'jamApproved' => (bool) $event->jam_approval, 'clinicApproved' => (bool) $event->clinic_approval,
                    'canApprove' => $canPost && $event->status === 'review' && ! ($jam ? $event->jam_approval : $event->clinic_approval),
                ];
            });

            return [
                'uuid' => $row->uuid, 'slip' => $row->slip, 'date' => $row->created_at, 'posted' => $posted,
                'paid' => $paid, 'total' => $row->total_cents, 'events' => $history,
            ];
        });
        $reconciliation = app(ClinicReconciliation::class)->totals($selected);
        $banks = [];
        if ($approve) {
            foreach (['JAM_OPTICUS', $selected] as $entity) {
                $entityId = Entity::where('code', $entity)->value('id');
                $banks[$entity] = $entityId ? BankAccount::withoutGlobalScope('entity')->usableBy($entityId)->where('is_active', true)->pluck('name', 'id') : [];
            }
        }
        $payments = DB::table('clinic_postings')->where('clinic', $selected)->where('kind', '!=', 'transfer')->latest()->paginate(25, ['*'], 'payments')->withQueryString();

        $reversed = DB::table('clinic_postings')->where('clinic', $selected)
            ->whereIn('reference', $payments->pluck('id')->map(fn ($id) => 'REV-'.$id))->pluck('reference');
        $payments->through(fn ($p) => [
            'reference' => $p->reference, 'date' => $p->created_at, 'amount' => array_sum(json_decode($p->allocations, true)),
            'reversible' => $approve && $p->kind === 'payment' && ! $reversed->contains('REV-'.$p->id),
        ]);

        return Inertia::render('reports/merchandise-transfers', compact('historyRows', 'historySummary', 'valuationOffline', 'pendingValuation', 'valuationAsOf', 'filters', 'units', 'rows', 'totals', 'selected', 'clinics', 'enabled', 'banks', 'reconciliation', 'canPost', 'approve', 'payments', 'jam', 'routeEnabled', 'canConvert'));
    }

    private function amounts(object $row): array
    {
        return [$row->posted_cents, $row->settled_cents];
    }
}
