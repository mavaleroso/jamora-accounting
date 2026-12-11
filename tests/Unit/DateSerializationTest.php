<?php

use App\Models\Bill;
use App\Models\ComplianceItem;
use App\Models\Employee;
use App\Models\EmployeeBenefit;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\PayrollPeriod;
use App\Models\ShiftRoster;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

test('all models serialize date casts as Y-m-d without timezone day shift', function () {
    $modelFiles = glob(dirname(__DIR__, 2).'/app/Models/*.php');
    $bareDateCasts = [];

    foreach ($modelFiles as $file) {
        $class = 'App\\Models\\'.basename($file, '.php');
        if (! is_subclass_of($class, Model::class)) {
            continue;
        }

        $reflection = new ReflectionClass($class);
        if ($reflection->isAbstract()) {
            continue;
        }

        /** @var Model $instance */
        $instance = $reflection->newInstanceWithoutConstructor();
        foreach ($instance->getCasts() as $attribute => $cast) {
            if ($cast === 'date' || $cast === 'immutable_date') {
                $bareDateCasts[] = "{$class}::{$attribute} => '{$cast}'";
            }
        }
    }

    expect($bareDateCasts)->toBe([]);
});

test('employee date fields serialize as exact calendar dates in Asia/Manila', function () {
    $previousTz = date_default_timezone_get();
    date_default_timezone_set('Asia/Manila');

    try {
        $employee = new Employee([
            'birth_date' => '1990-05-10',
            'hire_date' => '2026-01-15',
            'regularization_date' => '2026-07-15',
            'separation_date' => '2026-12-01',
        ]);

        $serialized = $employee->toArray();

        expect($serialized['birth_date'])->toBe('1990-05-10')
            ->and($serialized['hire_date'])->toBe('2026-01-15')
            ->and($serialized['regularization_date'])->toBe('2026-07-15')
            ->and($serialized['separation_date'])->toBe('2026-12-01');
    } finally {
        date_default_timezone_set($previousTz);
    }
});

test('other models with date fields serialize as exact calendar dates in Asia/Manila', function () {
    $previousTz = date_default_timezone_get();
    date_default_timezone_set('Asia/Manila');

    try {
        expect((new User(['birthdate' => '1992-03-20', 'date_started' => '2025-04-01']))->toArray())
            ->toMatchArray(['birthdate' => '1992-03-20', 'date_started' => '2025-04-01']);

        expect((new PayrollPeriod(['start_date' => '2026-05-01', 'end_date' => '2026-05-15', 'pay_date' => '2026-05-20']))->toArray())
            ->toMatchArray(['start_date' => '2026-05-01', 'end_date' => '2026-05-15', 'pay_date' => '2026-05-20']);

        expect((new Bill(['bill_date' => '2026-05-02', 'due_date' => '2026-06-01']))->toArray())
            ->toMatchArray(['bill_date' => '2026-05-02', 'due_date' => '2026-06-01']);

        expect((new Invoice(['invoice_date' => '2026-05-03', 'due_date' => '2026-06-02']))->toArray())
            ->toMatchArray(['invoice_date' => '2026-05-03', 'due_date' => '2026-06-02']);

        expect((new JournalEntry(['entry_date' => '2026-05-04']))->toArray()['entry_date'])->toBe('2026-05-04');
        expect((new EmployeeBenefit(['effective_date' => '2026-05-05', 'end_date' => '2026-12-31']))->toArray())
            ->toMatchArray(['effective_date' => '2026-05-05', 'end_date' => '2026-12-31']);
        expect((new ComplianceItem(['due_date' => '2026-05-10']))->toArray()['due_date'])->toBe('2026-05-10');
        expect((new ShiftRoster(['roster_date' => '2026-05-11']))->toArray()['roster_date'])->toBe('2026-05-11');
    } finally {
        date_default_timezone_set($previousTz);
    }
});
