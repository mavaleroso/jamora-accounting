<?php

namespace App\Services\Optical;

use Illuminate\Http\Client\HttpClientException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Validator;

class ClinicImport
{
    public static function accounts(string $clinic): array
    {
        return match ($clinic) {
            'A_JAMORA' => ['1100', '2000'],'AL_JAMORA' => ['1120', '2230']
        };
    }

    public function receive(array $row): void
    {
        Validator::make($row, [
            'cursor' => 'required|integer|min:1',
            'event.version' => 'required|in:2',
            'event.occurred_at' => 'required|date',
            'event.lines.*.cost_cents' => 'required|integer|min:1',
            'event.lines.*.stock' => ['required', 'regex:/^(frame|lens|accessory|solution):[0-9]+$/'],
            'event.uuid' => 'required|uuid',
            'event.transfer' => 'required|uuid',
            'event.revision' => 'required|integer|min:1',
            'event.clinic' => 'required|in:A_JAMORA,AL_JAMORA',
            'event.order_id' => 'required|integer|min:1',
            'event.slip' => 'required|string',
            'event.lines' => 'required|array|min:1',
            'event.lines.*.quantity' => 'required|integer|in:1,-1',
            'event.lines.*.unit_cents' => 'required|integer|min:1',
            'event.lines.*.line_uuid' => 'required|uuid|distinct',
            'event.delta_cents' => 'required|integer',
        ])->validate();
        $e = $row['event'];
        foreach ($e['lines'] as $line) {
            abort_unless(is_int($line['quantity']) && is_int($line['cost_cents']) && is_int($line['unit_cents']), 422);
            abort_if($e['clinic'] === 'AL_JAMORA' && $line['unit_cents'] !== $line['cost_cents'], 422);
        }
        abort_unless(array_sum(array_map(fn ($l) => $l['quantity'] * $l['unit_cents'], $e['lines'])) === $e['delta_cents'], 422);
        DB::transaction(function () use ($e, $row) {
            $prior = DB::table('clinic_inbox')->where('uuid', $e['uuid'])->lockForUpdate()->first();
            if ($prior) {
                abort_unless($prior->cursor == $row['cursor'] && json_decode($prior->payload, true) == $e, 409);

                return;
            }
            $q = DB::table('clinic_documents')->where('uuid', $e['transfer']);
            $doc = $q->lockForUpdate()->first();
            abort_unless(($doc?->revision ?? 0) + 1 === $e['revision'] && (! $doc || ($doc->clinic === $e['clinic'] && $doc->order_id == $e['order_id'])), 409);
            // A reversal must unwind precisely the unit and cost originally issued.
            $active = [];
            foreach (DB::table('clinic_inbox')->where('transfer', $e['transfer'])->orderBy('revision')->pluck('payload') as $payload) {
                foreach (json_decode($payload, true, flags: JSON_THROW_ON_ERROR)['lines'] as $priorLine) {
                    $active[$priorLine['line_uuid']] = $priorLine['quantity'] > 0 ? $priorLine : null;
                }
            }
            foreach ($e['lines'] as $line) {
                $id = $line['line_uuid'];
                $old = $active[$id] ?? null;
                if ($line['quantity'] === -1) {
                    abort_unless($old && $old['stock'] === $line['stock'] && $old['cost_cents'] === $line['cost_cents'] && $old['unit_cents'] === $line['unit_cents'], 409);
                    unset($active[$id]);
                } else {
                    abort_if($old !== null, 409);
                    $active[$id] = $line;
                }
            }
            $total = ($doc?->total_cents ?? 0) + $e['delta_cents'];
            abort_if($total < 0, 409);
            DB::table('clinic_documents')->updateOrInsert(['uuid' => $e['transfer']], ['order_id' => $e['order_id'], 'slip' => $e['slip'], 'clinic' => $e['clinic'], 'revision' => $e['revision'], 'total_cents' => $total, 'created_at' => $doc?->created_at ?? now(), 'updated_at' => now()]);
            DB::table('clinic_inbox')->insert(['cursor' => $row['cursor'], 'uuid' => $e['uuid'], 'transfer' => $e['transfer'], 'revision' => $e['revision'], 'payload' => json_encode($e, JSON_THROW_ON_ERROR), 'created_at' => now(), 'updated_at' => now()]);
        });
    }

    public function pendingValuation(): array
    {
        $snapshot = cache()->get('clinic.pending_valuation', []);
        if (($snapshot['as_of'] ?? '') >= now()->subSeconds(30)->toDateTimeString()
            || ! filled(config('optical.api_base_url')) || ! filled(config('optical.api_token'))) {
            return $snapshot;
        }

        // The ledger can display current exceptions without importing or acknowledging any events.
        $url = rtrim(config('optical.api_base_url'), '/').'/api/v1/accounting/transfers';
        try {
            $items = Http::withToken(config('optical.api_token'))->acceptJson()->timeout(4)
                ->get($url, ['pending_only' => 1])->throw()->json('pending_valuation');
            if (is_array($items)) {
                $snapshot = ['items' => $items, 'as_of' => now()->toDateTimeString()];
                cache()->forever('clinic.pending_valuation', $snapshot);

                return $snapshot;
            }
        } catch (HttpClientException $error) {
            report($error);
        }

        return $snapshot + ['offline' => true];
    }

    public function importHistory(): int
    {
        abort_unless(filled(config('optical.api_base_url')) && filled(config('optical.api_token')), 503);
        $url = rtrim(config('optical.api_base_url'), '/').'/api/v1/accounting/transfer-history';
        $rows = [];
        $after = 0;
        do {
            $page = Http::withToken(config('optical.api_token'))->acceptJson()->timeout(30)
                ->get($url, ['after' => $after])->throw()->json('data');
            abort_unless(is_array($page), 502);
            foreach ($page as $row) {
                $record = Validator::make($row, [
                    'order_id' => 'required|integer|gt:0',
                    'clinic' => 'required|in:A_JAMORA,AL_JAMORA',
                    'slip' => 'required|string',
                    'ordered_at' => 'required|date',
                    'captured_at' => 'required|date',
                    'released' => 'required|boolean',
                    'units' => 'required|integer|min:1',
                    'value_cents' => 'present|nullable|integer|min:0',
                    'items' => 'required|json',
                ])->validate();
                abort_unless($record['order_id'] > $after, 502);
                $after = $record['order_id'];
                $rows[] = $record;
            }
        } while (count($page) > 0);

        if ($rows) {
            DB::transaction(function () use ($rows) {
                foreach (array_chunk($rows, 150) as $chunk) {
                    DB::table('clinic_order_history')->upsert($chunk, ['order_id']);
                }
                DB::table('clinic_order_history')->whereNotIn('order_id', array_column($rows, 'order_id'))->delete();
            });
        }

        return count($rows);
    }

    public function sync(): void
    {
        abort_unless(filled(config('optical.api_base_url')) && filled(config('optical.api_token')), 503);
        $url = rtrim(config('optical.api_base_url'), '/').'/api/v1/accounting/transfers';
        $client = fn () => Http::withToken(config('optical.api_token'))->acceptJson()->timeout(10);
        $response = $client()->get($url, ['after' => DB::table('clinic_inbox')->max('cursor') ?? 0])->throw();
        $rows = $response->json('data');
        $pending = $response->json('pending_valuation');
        if (is_array($pending)) {
            cache()->forever('clinic.pending_valuation', ['items' => $pending, 'as_of' => now()->toDateTimeString()]);
        }
        foreach ($rows as $row) {
            $this->receive($row);
        }
        foreach (DB::table('clinic_inbox')->where('dirty', true)->orderBy('cursor')->limit(100)->get() as $event) {
            $client()->post("$url/$event->transfer/acknowledge", ['status' => $event->status, 'uuid' => $event->uuid, 'reference' => 'CT-'.$event->cursor])->throw();
            DB::table('clinic_inbox')->where('uuid', $event->uuid)->where('status', $event->status)->update(['dirty' => false]);
        }
        foreach (DB::table('clinic_documents')->where('dirty', true)->limit(100)->get() as $doc) {
            $allocations = [];
            foreach (DB::table('clinic_postings')->where('clinic', $doc->clinic)->where('kind', '!=', 'transfer')->orderBy('id')->cursor() as $p) {
                $cents = json_decode($p->allocations, true)[$doc->uuid] ?? null;
                if ($cents !== null) {
                    $allocations[] = ['reference' => $p->reference, 'amount_cents' => $cents, 'date' => $p->created_at];
                }
            }
            $client()->post("$url/$doc->uuid/settlement-status", ['allocations' => $allocations, 'revision' => $doc->balance_revision, 'posted_cents' => $doc->posted_cents, 'settled_cents' => $doc->settled_cents])->throw();
            DB::table('clinic_documents')->where('uuid', $doc->uuid)->where('balance_revision', $doc->balance_revision)->update(['dirty' => false]);
        }
    }
}
