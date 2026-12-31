<?php

namespace App\Services\Optical;

use App\Support\WorkbookChart;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class ClinicValuation
{
    public static function net(int $gross): int
    {
        return intdiv($gross * 100 + 56, 112);
    }

    /** Signed cents by ledger. A positive value debits the account. */
    public static function entries(array $event, bool $inputVat): array
    {
        $clinic = $event['clinic'];
        $entries = ['JAM_OPTICUS' => [], $clinic => []];
        $add = static function ($entity, $code, $amount) use (&$entries) {
            if ($amount !== 0) {
                $entries[$entity][] = [$code, $amount];
            }
        };
        foreach ($event['lines'] as $line) {
            $category = WorkbookChart::category(explode(':', $line['stock'])[0]);
            $inventory = 1200 + $category;
            $cost = $line['cost_cents'] * $line['quantity'];
            $add('JAM_OPTICUS', $inventory, -$cost);
            if ($clinic === 'AL_JAMORA') {
                $add('JAM_OPTICUS', 1120, $cost);
                $add($clinic, $inventory, $cost);
                $add($clinic, 2230, -$cost);

                continue;
            }
            $gross = $line['unit_cents'] * $line['quantity'];
            $net = self::net($line['unit_cents']) * $line['quantity'];
            $add('JAM_OPTICUS', 1100, $gross);
            $add('JAM_OPTICUS', 4020 + min(2, $category), -$net);
            $add('JAM_OPTICUS', 2100, $net - $gross);
            $add('JAM_OPTICUS', 5010 + $category, $cost);
            $add($clinic, $inventory, $inputVat ? $net : $gross);
            $add($clinic, 1310, $inputVat ? $gross - $net : 0);
            $add($clinic, 2000, -$gross);
        }

        return $entries;
    }

    /** Reconstruct the active, posted acquisition costs by POS line UUID. */
    public static function costs(string $transfer): array
    {
        $costs = [];
        foreach (DB::table('clinic_inbox')->where('transfer', $transfer)->where('status', 'posted')->orderBy('revision')->get() as $row) {
            $event = json_decode($row->payload, true, flags: JSON_THROW_ON_ERROR);
            if ($event['version'] !== 2) {
                throw ValidationException::withMessages(['transfer' => 'Reconcile the legacy merchandise transfer before billing.']);
            }
            foreach ($event['lines'] as $line) {
                if ($line['quantity'] === -1) {
                    unset($costs[$line['line_uuid']]);
                } else {
                    $costs[$line['line_uuid']] = $row->input_vat ? self::net($line['unit_cents']) : $line['unit_cents'];
                }
            }
        }

        return $costs;
    }
}
