<?php

namespace App\Services\Optical;

use Illuminate\Support\Facades\DB;

class ClinicReconciliation
{
    public function totals(string $clinic): array
    {
        [$ar,$ap] = ClinicImport::accounts($clinic);
        $docs = DB::table('clinic_documents')->where('clinic', $clinic);
        $expected = (int) (clone $docs)->sum('posted_cents') - (int) (clone $docs)->sum('settled_cents');
        $pending = (int) (clone $docs)->sum('total_cents') - (int) (clone $docs)->sum('posted_cents');
        $jam = $this->balance($clinic, 'jam_entry', 'JAM_OPTICUS', $ar);
        $receiver = -$this->balance($clinic, 'clinic_entry', $clinic, $ap);

        return ['documents' => $expected, 'jam' => $jam, 'clinic' => $receiver, 'pending' => $pending, 'matched' => $expected === $jam && $jam === $receiver];
    }

    private function balance(string $clinic, string $column, string $company, string $code): int
    {
        $total = DB::table('clinic_postings as p')->join('journal_entries as j', 'j.id', '=', 'p.'.$column)
            ->join('journal_entry_lines as l', 'l.journal_entry_id', '=', 'j.id')
            ->join('accounts as a', 'a.id', '=', 'l.account_id')
            ->join('entities as e', 'e.id', '=', 'j.entity_id')
            ->where('p.clinic', $clinic)->where('j.source_type', 'clinic_transfer')->where('j.status', 'posted')->whereNull('j.deleted_at')->where('e.code', $company)->where('a.code', $code)->sum(DB::raw('l.debit - l.credit'));

        return (int) round($total * 100);
    }
}
