<?php

namespace App\Services\Reports;

use App\Models\Partner;
use App\Models\Vendor;
use App\Support\EntityContext;
use Illuminate\Support\Facades\DB;

/** Trade balances are allocated by transfer, including all revisions on its order slip. */
final class ClinicTradeBalances
{
    public static function documents(string $type, string $asOf): array
    {
        $seller = $type === 'ar';
        $entity = app(EntityContext::class)->current();
        if ($entity?->code !== ($seller ? 'JAM_OPTICUS' : 'A_JAMORA')) {
            return [];
        }

        $party = $seller ? Partner::where('code', 'CLINIC-AJO')->first() : Vendor::where('code', 'SUPPLIER-JAM')->first();
        if (! $party || $party->external_source !== 'clinic_transfer') {
            return [];
        }
        $docs = DB::table('clinic_documents')->where('clinic', 'A_JAMORA')->get()->keyBy('uuid');
        $entries = DB::table('clinic_postings as p')
            ->join('journal_entries as j', 'j.id', '=', $seller ? 'p.jam_entry' : 'p.clinic_entry')
            ->where('j.entity_id', $entity->id)->where('p.clinic', 'A_JAMORA')
            ->where('j.status', 'posted')->whereNull('j.deleted_at')->whereDate('j.entry_date', '<=', $asOf)
            ->orderBy('j.entry_date')->orderBy('p.id')
            ->select('p.id', 'p.kind', 'p.allocations', 'p.reference', 'j.entry_date')->cursor();
        $refs = DB::table('clinic_inbox')->whereNotNull('wholesale_reference')->pluck('wholesale_reference', 'cursor');
        $rows = [];
        foreach ($entries as $entry) {
            foreach (json_decode($entry->allocations, true, flags: JSON_THROW_ON_ERROR) as $uuid => $amount) {
                $doc = $docs[$uuid];
                $rows[$uuid] ??= [
                    'id' => -$entry->id, 'number' => $doc->slip, 'external_ref' => null,
                    'party_id' => $party->id, 'party_code' => $party->code, 'party_name' => $party->name,
                    'role' => $seller ? 'customer' : 'vendor', 'branch' => $entity->name,
                    'doc_date' => substr($entry->entry_date, 0, 10), 'due_date' => null,
                    'total' => 0, 'paid_as_of' => 0,
                    'url' => '/clinic-transfers?clinic=A_JAMORA&slip='.rawurlencode($doc->slip),
                ];
                if ($entry->kind === 'transfer') {
                    $rows[$uuid]['external_ref'] ??= $refs[substr($entry->reference, 3)] ?? null;
                    $rows[$uuid]['total'] += $amount;
                } else {
                    $rows[$uuid]['paid_as_of'] += $amount;
                }
            }
        }
        foreach ($rows as &$row) {
            $row['total'] /= 100;
            $row['paid_as_of'] /= 100;
        }

        return array_values($rows);
    }
}
