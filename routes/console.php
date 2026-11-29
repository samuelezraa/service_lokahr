<?php

use App\Jobs\CalculateEmployeeMetricsJob;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Menjalankan CalculateEmployeeMetricsJob setiap hari pukul 01:00 WIB
Schedule::job(new CalculateEmployeeMetricsJob)
    ->dailyAt('01:00')
    ->timezone('Asia/Jakarta')
    ->withoutOverlapping();