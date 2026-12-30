<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Registration only: the provider cannot run without both server opt-in and
// an administrator's current approved settings. Do not start cron here.
\Illuminate\Support\Facades\Schedule::command('school:fee-reminders --dispatch')
    ->hourly()
    ->when(fn()=>filter_var(config('fee-reminders.enabled'),FILTER_VALIDATE_BOOLEAN)
        && \App\Services\FeeReminderDispatch::ready()
        && app(\App\Services\FeeReminderDispatch::class)->state()['effective'])
    ->withoutOverlapping(120); 
// Communication transport and automatic schedule both require explicit server opt-in.
Artisan::command('school:communicate-dispatch', function () {
    $this->info(app(\App\Http\Controllers\CommunicateController::class)->dispatchDue().' due batches processed.');
})->purpose('Dispatch explicitly queued, due communication messages');
\Illuminate\Support\Facades\Schedule::command('school:communicate-dispatch')->everyMinute()
    ->when(fn()=>filter_var(config('communicate.enabled'),FILTER_VALIDATE_BOOLEAN)&&filter_var(config('communicate.schedule_enabled'),FILTER_VALIDATE_BOOLEAN))->withoutOverlapping(120);

Artisan::command('school:backup-create', function () {
    $name = app(\App\Services\DatabaseBackup::class)->create();
    $this->info('Backup created: '.$name);
})->purpose('Create a signed, private database backup');

Artisan::command('school:backup-restore {name} {--target=}', function () {
    $target = (string) $this->option('target');
    if (! $target || ! $this->confirm('Restore into the separately configured empty database '.$target.'? The live school database will not be used.')) {
        return 1;
    }
    app(\App\Services\DatabaseBackup::class)->restoreIsolated($this->argument('name'), $target);
    $this->info('Isolated restore finished. Verify data and files before any deployment switch.');
    return 0;
})->purpose('Restore a signed backup to a separate empty database');

\Illuminate\Support\Facades\Schedule::command('school:backup-create')->dailyAt('02:00')
    ->when(fn () => filter_var(config('school-backup.scheduled'), FILTER_VALIDATE_BOOLEAN))
    ->withoutOverlapping(120);

