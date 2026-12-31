<?php

use App\Models\Entity;
use App\Services\DueTasks;
use App\Services\Optical\ClinicImport;
use App\Services\Optical\ClinicReconciliation;
use App\Services\People\AttendanceCalculator;
use App\Services\People\ComplianceCalendar;
use App\Support\PrivateFiles;
use Carbon\Carbon;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Facades\Storage;

Artisan::command('clinic:reconcile', function (ClinicReconciliation $service) {
    $failed = false;
    foreach (['A_JAMORA', 'AL_JAMORA'] as $clinic) {
        $result = $service->totals($clinic);
        $this->line($clinic.' (centavos) '.json_encode($result));
        if (! $result['matched']) {
            $failed = true;
            logger()->error('Clinic journal mismatch', ['clinic' => $clinic] + $result);
        }
    }

    return $failed ? 1 : 0;
});
if (config('clinic.sync')) {
    Schedule::command('clinic:reconcile')->dailyAt('23:45')->withoutOverlapping();
}

Artisan::command('clinic:sync {--scheduled : Respect the automatic transfer sync setting}', function (ClinicImport $service) {
    if ($this->option('scheduled') && ! config('clinic.sync')) {
        return;
    }
    $service->sync();
});
if (config('clinic.sync')) {
    Schedule::command('clinic:sync')->everyMinute()->withoutOverlapping();
}
Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('compliance:generate', function (ComplianceCalendar $calendar) {
    foreach (Entity::query()->where('is_active', true)->get() as $entity) {
        $created = $calendar->ensureRecent($entity->id);
        $this->line("{$entity->code}: {$created} compliance item(s) created.");
    }
})->purpose('Create the statutory compliance calendar for this month and last month, for every active branch');

Artisan::command('attendance:close-day {date? : Day to close (Y-m-d); defaults to yesterday}', function (AttendanceCalculator $calculator) {
    $date = Carbon::parse($this->argument('date') ?? Carbon::yesterday())->toDateString();
    if ($date >= Carbon::today()->toDateString()) {
        $this->error('Close a day only after it has ended.');

        return 1;
    }

    foreach (Entity::query()->where('is_active', true)->get() as $entity) {
        $r = $calculator->closeDay($entity->id, $date);
        $this->line("{$entity->code} {$date}: {$r['absent']} absent, {$r['on_leave']} on leave, {$r['official_business']} official business, {$r['holiday']} holiday, {$r['skipped']} already recorded.");
    }

    return 0;
})->purpose('Record absences, unworked holidays, leave and official business for a finished day, for every active branch');

Artisan::command('uploads:make-private', function () {
    $public = Storage::disk('public');
    $private = Storage::disk(PrivateFiles::DISK);
    $moved = 0;

    foreach (['leave-attachments', 'compliance-evidence'] as $dir) {
        foreach ($public->allFiles($dir) as $path) {
            $private->put($path, $public->get($path));
            $public->delete($path);
            $moved++;
        }
    }

    $this->line("Moved {$moved} file(s) to private storage.");
})->purpose('Move leave attachments and compliance evidence uploaded before the switch off the public disk');

Artisan::command('housekeeping:run', function (DueTasks $tasks) {
    $done = $tasks->run(force: true, budgetSeconds: 300);
    if ($done === null) {
        $this->line('Already being done elsewhere.');

        return 0;
    }

    $this->line($done['days_closed'] === [] ? 'Attendance: no finished day left to close.' : 'Attendance closed for '.implode(', ', $done['days_closed']).'.');
    $this->line($done['compliance_created'] === null ? 'Compliance: checked earlier today.' : "Compliance: {$done['compliance_created']} item(s) created.");

    return 0;
})->purpose('Do the housekeeping that is due: close finished attendance days (payroll relies on them) and keep the compliance calendar current');

// Payroll relies on the closed days: without them absences go undeducted and unworked holidays unpaid.
Schedule::command('housekeeping:run')->everyTenMinutes()->withoutOverlapping();

Artisan::command('clinic:history', function (ClinicImport $service) {
    $this->line('Historical merchandise orders imported: '.$service->importHistory());
})->purpose('Refresh read-only merchandise history from Optical');
