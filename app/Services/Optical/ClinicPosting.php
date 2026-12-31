<?php

namespace App\Services\Optical;

use App\Models\Account;
use App\Models\InventoryMovement;
use App\Models\Invoice;
use App\Models\Journal;
use App\Models\Partner;
use App\Models\User;
use App\Models\Vendor;
use App\Services\Accounting\CashMovementService;
use App\Services\Accounting\JournalPostingService;
use App\Support\EntityContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ClinicPosting
{
    public function __construct(private OpticalRouter $router, private EntityContext $context, private JournalPostingService $journals) {}

    public function approve(string $uuid, User $user, ?string $reference = null): void
    {
        DB::transaction(function () use ($uuid, $user, $reference) {
            $q = DB::table('clinic_inbox')->where('uuid', $uuid);
            $event = $q->lockForUpdate()->first();
            abort_unless($event, 404);
            $e = json_decode($event->payload, true);
            $this->guard($e['clinic'], $user, true);
            if ($event->status === 'posted') {
                return;
            }
            $doc = DB::table('clinic_documents')->where('uuid', $event->transfer)->lockForUpdate()->first();
            if (DB::table('clinic_inbox')->where('transfer', $doc->uuid)->where('revision', '<', $event->revision)->where('status', '!=', 'posted')->exists()) {
                $this->fail('Review earlier events first.');
            }
            if ($e['version'] !== 2) {
                $this->fail('Reconcile this legacy transfer before cutover.');
            }
            $side = $this->context->current()->code === 'JAM_OPTICUS' ? 'jam_approval' : 'clinic_approval';
            if ($event->$side) {
                return;
            }
            if ($doc->clinic === 'A_JAMORA') {
                DB::table('clinic_billing_lock')->lockForUpdate()->first();
                $inputVat = $event->input_vat ?? DB::table('clinic_inbox')->where('transfer', $doc->uuid)->whereNotNull('input_vat')->value('input_vat') ?? config('clinic.ajo_input_vat');
                if (! in_array($inputVat, [true, false, 0, 1], true)) {
                    $this->fail('Configure A. Jamora input VAT eligibility before posting.');
                }
                if (! $this->router->entity('JAM_OPTICUS')->vatRegistered() || ($inputVat && ! $this->router->entity('A_JAMORA')->vatRegistered())) {
                    $this->fail('The company VAT registrations conflict with the wholesale tax settings.');
                }
                $event->input_vat = $inputVat;
                if ($side === 'jam_approval') {
                    $reference = trim((string) $reference);
                    if (! $reference || mb_strlen($reference) > 80 || Invoice::withTrashed()->where('bir_si_or_no', $reference)->lockForUpdate()->exists() || DB::table('clinic_inbox')->where('wholesale_reference', $reference)->exists()) {
                        $this->fail('Enter a unique JAM wholesale invoice or adjustment reference.');
                    }
                    $event->wholesale_reference = $reference;
                }
                $q->update(['input_vat' => $inputVat, 'wholesale_reference' => $event->wholesale_reference]);
            }
            $q->update([$side => $user->id, 'updated_at' => now()]);
            if (! $event->jam_approval && ! $event->clinic_approval) {
                return;
            }
            $delta = $e['delta_cents'];
            $entries = ClinicValuation::entries($e, (bool) $event->input_vat);
            if ($entries['JAM_OPTICUS'] || $entries[$doc->clinic]) {
                $this->pair($doc->clinic, 'CT-'.$event->cursor, [$doc->uuid => $delta], false, $user, substr($e['occurred_at'], 0, 10), entries: $entries, document: $event->wholesale_reference, stock: $e['lines']);
            }
            $q->update(['status' => 'posted', 'dirty' => true, 'updated_at' => now()]);
            $this->balance($doc, 'posted_cents', $delta);
        });
    }

    public function settle(string $clinic, string $ref, array $allocations, User $user, ?string $reverse = null, array $banks = []): void
    {
        DB::transaction(function () use ($clinic, $ref, $allocations, $user, $reverse, $banks) {
            $this->guard($clinic, $user);
            if ($reverse) {
                $original = DB::table('clinic_postings')->where('clinic', $clinic)->where('kind', 'payment')->where('reference', $reverse)->lockForUpdate()->first();
                abort_unless($original, 404);
                $ref = 'REV-'.$original->id;
                $banks = json_decode($original->banks ?? '[]', true);
                $allocations = array_map(fn ($amount) => -$amount, json_decode($original->allocations, true));
            } else {
                if (empty($banks['JAM_OPTICUS']) || empty($banks[$clinic])) {
                    $this->fail('Select the bank ledger for each company.');
                }
                if (($clinic === 'A_JAMORA') !== ((int) $banks['JAM_OPTICUS'] === (int) $banks[$clinic])) {
                    $this->fail('Use one shared bank for A. Jamora and separate banks for AL Jamora.');
                }
                $ref = 'PAY-'.$ref;
            }
            ksort($allocations);
            if (! $allocations) {
                $this->fail('Select transfers.');
            }
            foreach ($allocations as $uuid => $cents) {
                $doc = DB::table('clinic_documents')->where('clinic', $clinic)->where('uuid', $uuid)->lockForUpdate()->first();
                abort_unless($doc, 404);
                if (! is_int($cents) || (! $reverse && ($cents <= 0 || $cents > min($doc->posted_cents, $doc->total_cents) - $doc->settled_cents)) || $doc->settled_cents + $cents < 0) {
                    $this->fail('Invalid settlement allocation.');
                }
                $this->balance($doc, 'settled_cents', $cents);
            }
            $this->pair($clinic, $ref, $allocations, true, $user, today()->toDateString(), $banks);
        });
    }

    private function guard(string $clinic, User $user, bool $allowClinic = false): void
    {
        abort_unless(in_array($this->context->current()?->code, $allowClinic ? ['JAM_OPTICUS', $clinic] : ['JAM_OPTICUS'], true) && $user->can('journals.approve') && $user->can('clinic.post') && in_array($clinic, config('clinic.approved'), true), 403);
    }

    private function balance(object $doc, string $field, int $delta): void
    {
        DB::table('clinic_documents')->where('uuid', $doc->uuid)->update([$field => $doc->$field + $delta, 'balance_revision' => $doc->balance_revision + 1, 'dirty' => true, 'updated_at' => now()]);
    }

    private function pair(string $clinic, string $ref, array $allocations, bool $payment, User $user, string $date, array $banks = [], array $entries = [], ?string $document = null, array $stock = []): void
    {
        [$ar,$ap] = ClinicImport::accounts($clinic);
        $sum = array_sum($allocations);
        $ids = [];
        if (DB::table('clinic_postings')->where('reference', $ref)->exists()) {
            $this->fail('Reference already posted.');
        }
        foreach (['JAM_OPTICUS', $clinic] as $code) {
            $ids[] = $this->context->runAs($this->router->entity($code), function () use ($entries, $payment, $ar, $ap, $sum, $user, $ref, $date, $clinic, $banks, $code, $document, $stock) {
                $cash = app(CashMovementService::class);
                $bank = $payment ? $cash->bankAccountFor($banks[$code] ?? null) : null;
                if ($payment) {
                    $ledger = $cash->cashAccountFor($bank ? 'bank_transfer' : 'cash', $bank);
                    $amounts = $code === 'JAM_OPTICUS' ? [[$ledger->code, $sum], [$ar, -$sum]] : [[$ap, $sum], [$ledger->code, -$sum]];
                } else {
                    $amounts = $entries[$code];
                }
                $party = null;
                if ($clinic === 'A_JAMORA') {
                    $party = $code === 'JAM_OPTICUS'
                        ? Partner::firstOrCreate(['code' => 'CLINIC-AJO'], ['name' => 'A. Jamora Optical', 'type' => 'customer', 'is_active' => true, 'external_source' => 'clinic_transfer'])
                        : Vendor::firstOrCreate(['code' => 'SUPPLIER-JAM'], ['name' => 'JAM Opticus', 'is_active' => true, 'external_source' => 'clinic_transfer']);
                    if ($party->external_source !== 'clinic_transfer' || ! $party->is_active) {
                        $this->fail('Review the clinic customer or vendor mapping before posting.');
                    }
                }
                $accounts = Account::whereIn('code', array_unique(array_column($amounts, 0)))->where('is_active', true)->pluck('id', 'code');
                $lines = [];
                foreach ($amounts as [$account, $cents]) {
                    $identity = $party && in_array((string) $account, ['1100', '2000'], true) ? ['partner_type' => $party::class, 'partner_id' => $party->id] : [];
                    $lines[] = [...$identity, 'account_id' => $accounts[$account] ?? throw ValidationException::withMessages(['transfer' => "Account {$account} is missing or inactive in {$code}."]),
                        'debit' => max(0, $cents) / 100, 'credit' => max(0, -$cents) / 100];
                }
                $journal = $document ? ($code === 'JAM_OPTICUS' ? 'SJ' : 'PJ') : 'GJ';
                $entry = $this->journals->create(['journal_id' => Journal::where('code', $journal)->firstOrFail()->id, 'entry_date' => $date, 'reference' => $ref, 'memo' => trim('JAM Opticus / '.$clinic.' merchandise '.$document), 'source_system' => 'optical', 'source_type' => 'clinic_transfer'], $lines, $user);

                $posted = $this->journals->approveAndPost($entry, $user);
                if ($document && $code === 'JAM_OPTICUS') {
                    foreach ($stock as $line) {
                        InventoryMovement::create([
                            'journal_entry_id' => $posted->id, 'movement_reference' => $ref,
                            'movement_type' => 'sales_issue', 'quantity' => -$line['quantity'],
                            'stock_type' => explode(':', $line['stock'])[0],
                            'unit_cost' => $line['cost_cents'] / 100,
                            'total_cost' => $line['quantity'] * $line['cost_cents'] / 100,
                            'source_system' => 'optical', 'source_ref' => $ref.':'.$line['line_uuid'],
                            'accounting_link_type' => 'cogs', 'review_status' => 'matched',
                            'occurred_on' => $date, 'counterparty' => 'A. Jamora Optical',
                        ]);
                    }
                }
                if ($bank) {
                    $cash->recordBankLine($bank, ['txn_date' => $date, 'description' => 'Merchandise settlement '.$clinic, 'amount' => abs($sum) / 100, 'direction' => ($code === 'JAM_OPTICUS') === ($sum > 0) ? 'in' : 'out', 'reference' => $ref, 'source_type' => 'clinic_transfer', 'journal_entry_id' => $posted->id]);
                }

                return $posted->id;
            });
        }
        DB::table('clinic_postings')->insert(['reference' => $ref, 'clinic' => $clinic, 'jam_entry' => $ids[0], 'clinic_entry' => $ids[1], 'kind' => $payment ? ($sum < 0 ? 'reversal' : 'payment') : 'transfer', 'allocations' => json_encode($allocations), 'banks' => json_encode($banks), 'user_id' => $user->id, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['transfer' => $message]);
    }
}
