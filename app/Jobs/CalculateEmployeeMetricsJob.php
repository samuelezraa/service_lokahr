<?php

namespace App\Jobs;

use App\Models\Employee;
use Carbon\Carbon;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class CalculateEmployeeMetricsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function handle(): void
    {
        Log::info('CalculateEmployeeMetricsJob dimulai.');

        $employees = Employee::all();
        $now = Carbon::now();
        $updatedCount = 0;

        foreach ($employees as $employee) {
            $ageYears = null;
            $workMonths = null;

            if ($employee->getRawOriginal('birth_date')) {
                $birthDate = Carbon::parse($employee->getRawOriginal('birth_date'));
                $ageYears = (int) floor($birthDate->diffInYears($now));
            }

            if ($employee->getRawOriginal('join_date')) {
                $joinDate = Carbon::parse($employee->getRawOriginal('join_date'));
                $workMonths = (int) floor($joinDate->diffInMonths($now));
            }

            $employee->update([
                'age_years'            => $ageYears,
                'work_duration_months' => $workMonths,
            ]);

            $updatedCount++;
        }

        Log::info("CalculateEmployeeMetricsJob selesai. Total karyawan diperbarui: {$updatedCount}.");
    }
}
