<?php

namespace Database\Seeders;

use App\Models\DtrEntry;
use App\Models\Employee;
use App\Models\ShiftRoster;
use App\Models\ShiftTemplate;
use Carbon\Carbon;
use Illuminate\Database\Seeder;

/**
 * Seeds the 12-week CENTRO & ALJO custom weekly schedules (Nov 9, 2026 – Jan 31, 2027)
 * from the scanned weekly schedule sheets.
 *
 * Idempotent: uses updateOrCreate per (employee_id, roster_date) and skips days locked by payroll.
 *
 *   php artisan db:seed --class=CustomWeeklyScheduleSeeder
 */
class CustomWeeklyScheduleSeeder extends Seeder
{
    public const DUTY_TAG = 'Duty';

    /**
     * Week start dates (Monday) for the 12 weeks in the PDF.
     *
     * @var list<string>
     */
    private const WEEKS = [
        '2026-11-09', // W1: Nov 9 - Nov 15
        '2026-11-16', // W2: Nov 16 - Nov 22
        '2026-11-23', // W3: Nov 23 - Nov 29
        '2026-11-30', // W4: Nov 30 - Dec 6
        '2026-12-07', // W5: Dec 7 - Dec 13
        '2026-12-14', // W6: Dec 14 - Dec 20
        '2026-12-21', // W7: Dec 21 - Dec 27
        '2026-12-28', // W8: Dec 28 - Jan 3
        '2027-01-04', // W9: Jan 4 - Jan 10
        '2027-01-11', // W10: Jan 11 - Jan 17
        '2027-01-18', // W11: Jan 18 - Jan 24
        '2027-01-25', // W12: Jan 25 - Jan 31
    ];

    /**
     * Per-week rules for Garcia & Banias (day indices: 0=Mon .. 6=Sun).
     *
     * @return array<int, array{
     *     garcia: array{off: int, duty: list<int>, lunch: string|array<int, string>},
     *     banias: array{off: int, duty: list<int>, lunch: string|array<int, string>},
     * }>
     */
    private static function rotatingPairRules(): array
    {
        return [
            0 => [ // W1: Nov 9 - Nov 15
                'garcia' => ['off' => 6, 'duty' => [2], 'lunch' => '11:00:00'],
                'banias' => ['off' => 2, 'duty' => [0, 1, 3, 4, 5, 6], 'lunch' => '12:00:00'],
            ],
            1 => [ // W2: Nov 16 - Nov 22
                'garcia' => ['off' => 2, 'duty' => [6], 'lunch' => '11:00:00'],
                'banias' => ['off' => 6, 'duty' => [0, 1, 2, 3, 4, 5], 'lunch' => '12:00:00'],
            ],
            2 => [ // W3: Nov 23 - Nov 29
                'garcia' => ['off' => 6, 'duty' => [3], 'lunch' => '11:00:00'],
                'banias' => ['off' => 3, 'duty' => [0, 1, 2, 4, 5, 6], 'lunch' => '12:00:00'],
            ],
            3 => [ // W4: Nov 30 - Dec 6
                'garcia' => ['off' => 3, 'duty' => [1, 2, 4, 5, 6], 'lunch' => '12:00:00'],
                'banias' => ['off' => 6, 'duty' => [0, 3], 'lunch' => '11:00:00'],
            ],
            4 => [ // W5: Dec 7 - Dec 13
                'garcia' => ['off' => 6, 'duty' => [0, 1, 2, 3, 4, 5], 'lunch' => '12:00:00'],
                'banias' => ['off' => 3, 'duty' => [6], 'lunch' => '11:00:00'],
            ],
            5 => [ // W6: Dec 14 - Dec 20
                'garcia' => ['off' => 3, 'duty' => [0, 1, 2, 4, 5, 6], 'lunch' => '12:00:00'],
                'banias' => ['off' => 6, 'duty' => [3], 'lunch' => '11:00:00'],
            ],
            6 => [ // W7: Dec 21 - Dec 27
                'garcia' => ['off' => 6, 'duty' => [0, 1, 2, 3, 4, 5], 'lunch' => '12:00:00'],
                'banias' => ['off' => 3, 'duty' => [6], 'lunch' => '11:00:00'],
            ],
            7 => [ // W8: Dec 28 - Jan 3 (mid-week lunch & duty swap)
                'garcia' => [
                    'off' => 3,
                    'duty' => [0, 1, 2, 6],
                    'lunch' => [0 => '12:00:00', 1 => '12:00:00', 2 => '12:00:00', 4 => '11:00:00', 5 => '11:00:00', 6 => '12:00:00'],
                ],
                'banias' => [
                    'off' => 6,
                    'duty' => [3, 4, 5],
                    'lunch' => [0 => '11:00:00', 1 => '11:00:00', 2 => '11:00:00', 3 => '12:00:00', 4 => '12:00:00', 5 => '12:00:00'],
                ],
            ],
            8 => [ // W9: Jan 4 - Jan 10
                'garcia' => ['off' => 6, 'duty' => [3], 'lunch' => '11:00:00'],
                'banias' => ['off' => 3, 'duty' => [0, 1, 2, 4, 5, 6], 'lunch' => '12:00:00'],
            ],
            9 => [ // W10: Jan 11 - Jan 17
                'garcia' => ['off' => 3, 'duty' => [6], 'lunch' => '11:00:00'],
                'banias' => ['off' => 6, 'duty' => [0, 1, 2, 3, 4, 5], 'lunch' => '12:00:00'],
            ],
            10 => [ // W11: Jan 18 - Jan 24
                'garcia' => ['off' => 6, 'duty' => [3], 'lunch' => '11:00:00'],
                'banias' => ['off' => 3, 'duty' => [0, 1, 2, 4, 5, 6], 'lunch' => '12:00:00'],
            ],
            11 => [ // W12: Jan 25 - Jan 31
                'garcia' => ['off' => 3, 'duty' => [6], 'lunch' => '11:00:00'],
                'banias' => ['off' => 6, 'duty' => [0, 1, 2, 3, 4, 5], 'lunch' => '12:00:00'],
            ],
        ];
    }

    public function run(): void
    {
        $employeesByKey = [
            'garcia' => $this->findEmployee('Garcia', 'Juniza'),
            'banias' => $this->findEmployee('Banias', 'Leah'),
            'calimas' => $this->findEmployee('Calimas', 'Jerome'),
            'carillo' => $this->findEmployee('Carillo', 'Roselyn'),
            'cabunagan' => $this->findEmployee('Cabunagan', 'Sheila'),
            'tanieo' => $this->findEmployee('Tanieo', 'Jeffrey'),
            'lozano' => $this->findEmployee('Lozano', 'Jowie'),
            'llena' => $this->findEmployee('Llena', 'Sharmila'),
            'estobo' => $this->findEmployee('Estobo', 'Ed John'),
            'descipulo' => $this->findEmployee('Descipulo', 'Judevine'),
        ];

        $pairRules = self::rotatingPairRules();
        $seededCount = 0;

        foreach (self::WEEKS as $weekIndex => $weekStartStr) {
            $weekStart = Carbon::parse($weekStartStr)->startOfWeek();
            $isEvenWeek = ($weekIndex % 2) === 1;

            $weekPlan = [
                'garcia' => $pairRules[$weekIndex]['garcia'],
                'banias' => $pairRules[$weekIndex]['banias'],
                'calimas' => ['off' => $isEvenWeek ? 5 : 6, 'duty' => [], 'lunch' => '13:00:00'],
                'carillo' => ['off' => $isEvenWeek ? 6 : 5, 'duty' => [], 'lunch' => '12:00:00'],
                'cabunagan' => ['off' => 6, 'duty' => [], 'lunch' => '12:00:00'],
                'tanieo' => ['off' => 6, 'duty' => [], 'lunch' => '11:00:00'],
                'lozano' => ['off' => 6, 'duty' => [], 'lunch' => '11:00:00'],
                'llena' => ['off' => 6, 'duty' => [0, 1, 2, 3, 4, 5], 'lunch' => '12:00:00'],
                'estobo' => ['off' => 6, 'duty' => [], 'lunch' => '11:00:00'],
            ];

            if ($weekIndex >= 11) {
                $weekPlan['descipulo'] = ['off' => 6, 'duty' => [], 'lunch' => '11:00:00'];
            }

            foreach ($weekPlan as $key => $rule) {
                $employee = $employeesByKey[$key] ?? null;
                if (! $employee) {
                    continue;
                }

                $default = ShiftTemplate::defaultShift($employee->entity_id);
                $defaultTpl = $employee->defaultShiftTemplate;

                for ($dayOffset = 0; $dayOffset < 7; $dayOffset++) {
                    $dateStr = (clone $weekStart)->addDays($dayOffset)->toDateString();

                    $isLocked = DtrEntry::query()
                        ->withoutEntityScope()
                        ->where('employee_id', $employee->id)
                        ->whereDate('work_date', $dateStr)
                        ->where('status', DtrEntry::STATUS_LOCKED)
                        ->exists();

                    if ($isLocked) {
                        continue;
                    }

                    $isRestDay = $dayOffset === $rule['off'];
                    $isDuty = ! $isRestDay && in_array($dayOffset, $rule['duty'], true);
                    $lunch = is_array($rule['lunch'])
                        ? ($rule['lunch'][$dayOffset] ?? null)
                        : $rule['lunch'];

                    ShiftRoster::withoutEntityScope()->updateOrCreate(
                        [
                            'employee_id' => $employee->id,
                            'roster_date' => $dateStr,
                        ],
                        [
                            'entity_id' => $employee->entity_id,
                            'shift_template_id' => $isRestDay ? null : ($defaultTpl?->id ?? $default['id']),
                            'shift_name' => $isRestDay ? 'Rest Day' : ($defaultTpl?->name ?? $default['name']),
                            'shift_start' => $isRestDay ? null : Carbon::parse($defaultTpl?->start_time ?? $default['start'])->format('H:i:s'),
                            'shift_end' => $isRestDay ? null : Carbon::parse($defaultTpl?->end_time ?? $default['end'])->format('H:i:s'),
                            'break_minutes' => $isRestDay ? 0 : ($defaultTpl?->break_minutes ?? $default['break_minutes']),
                            'break_start' => $isRestDay ? null : $lunch,
                            'grace_minutes' => $isRestDay ? 0 : ($defaultTpl?->grace_minutes ?? $default['grace_minutes']),
                            'is_rest_day' => $isRestDay,
                            'duty_tag' => $isDuty ? self::DUTY_TAG : null,
                            'status' => ShiftRoster::STATUS_PUBLISHED,
                            'published_at' => now(),
                        ]
                    );
                    $seededCount++;
                }
            }
        }

        $missing = collect($employeesByKey)->filter(fn ($e) => $e === null)->keys()->all();
        $this->command?->info("Seeded {$seededCount} custom weekly schedule entries (Nov 9, 2026 – Jan 31, 2027).");
        if ($missing !== []) {
            $this->command?->warn('Skipped employees not found in database: '.implode(', ', $missing));
        }
    }

    private function findEmployee(string $lastname, string $firstnamePrefix): ?Employee
    {
        return Employee::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->whereRaw('LOWER(lastname) = ?', [strtolower($lastname)])
            ->whereRaw('LOWER(firstname) LIKE ?', [strtolower($firstnamePrefix).'%'])
            ->with(['defaultShiftTemplate' => fn ($q) => $q->withoutGlobalScope('entity')])
            ->first();
    }
}
