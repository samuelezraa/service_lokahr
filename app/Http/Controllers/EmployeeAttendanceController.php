<?php

namespace App\Http\Controllers;

use App\Models\Employee;
use App\Models\EmployeeAttendance;
use App\Models\EmployeeAttendanceDetail;
use App\Models\Period;
use App\Models\Schedule;
use App\Models\ScheduleDailyDetail;
use App\Models\ScheduleDetail;
use Carbon\Carbon;
use Illuminate\Http\Request;

class EmployeeAttendanceController extends Controller
{
    public function syncAttendancesForPeriod(string $period, bool $forceOverwrite = false): void
    {
        $periodModel = $this->resolvePeriodModel($period);

        if (!$periodModel || !$periodModel->start_date || !$periodModel->end_date) {
            return;
        }

        $periodCode = (string) ($periodModel->code ?: $period);
        $startDate  = Carbon::parse($periodModel->start_date)->startOfDay();
        $endDate    = Carbon::parse($periodModel->end_date)->startOfDay();
        $totalDays  = $startDate->diffInDays($endDate) + 1;

        $isHistoricalPeriod = (bool) ($periodModel->is_closed ?? false)
            || $endDate->lt(Carbon::today());

        $effectiveOverwrite = $forceOverwrite && !$isHistoricalPeriod;

        $employees = Employee::with([
            'department',
            'subDepartment',
            'position',
            'grade',
            'workScheduleScheme',
        ])->where('is_active', true)->get();

        foreach ($employees as $emp) {
            $this->syncSingleEmployeeAttendance(
                $emp,
                $periodModel,
                $periodCode,
                $startDate,
                $endDate,
                $totalDays,
                $isHistoricalPeriod,
                $effectiveOverwrite
            );
        }
    }

    private function resolvePeriodModel(string $period): ?Period
    {
        $periodModel = Period::where('code', $period)
            ->orWhere('id', $period)
            ->first();

        if (!$periodModel && preg_match('/^\d{4}-\d{2}$/', $period)) {
            $periodModel = Period::where('start_date', 'like', "{$period}%")
                ->orWhere('end_date', 'like', "{$period}%")
                ->first();
        }

        return $periodModel;
    }

    private function syncSingleEmployeeAttendance(
        Employee $emp,
        Period $periodModel,
        string $periodCode,
        Carbon $startDate,
        Carbon $endDate,
        int $totalDays,
        bool $isHistoricalPeriod,
        bool $effectiveOverwrite
    ): void {
        $dayNames = [
            0 => 'Minggu',
            1 => 'Senin',
            2 => 'Selasa',
            3 => 'Rabu',
            4 => 'Kamis',
            5 => 'Jumat',
            6 => 'Sabtu',
        ];

        $empCodeStr = !empty($emp->employee_id) ? trim((string) $emp->employee_id) : null;
        $nipStr     = !empty($emp->nip) ? trim((string) $emp->nip) : null;

        /** @var EmployeeAttendance|null $attendance */
        $attendance = EmployeeAttendance::where('period_code', $periodCode)
            ->where(function ($q) use ($emp, $empCodeStr, $nipStr) {
                if ($empCodeStr) {
                    $q->where('employee_id', $empCodeStr)
                      ->orWhere('employee_id', (string) $emp->id);
                } else {
                    $q->where('employee_id', (string) $emp->id);
                }

                if ($nipStr) {
                    $q->orWhere('nip', $nipStr);
                }
            })
            ->first();

        /** @var Schedule|null $periodSchedule */
        $periodSchedule = Schedule::with('dailyDetails')
            ->where('period_code', $periodCode)
            ->where(function ($q) use ($emp, $nipStr) {
                $q->where('employee_id', $emp->id);
                if ($nipStr) {
                    $q->orWhere('nip', $nipStr);
                }
            })
            ->first();

        $latestDetails = ScheduleDetail::whereHas('schedule', function ($q) use ($emp, $nipStr) {
            $q->where('employee_id', $emp->id);
            if ($nipStr) {
                $q->orWhere('nip', $nipStr);
            }
        })
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->get();

        $weeklyMap = collect();
        foreach ($latestDetails as $det) {
            $dayKey = strtolower(trim((string) $det->day_of_week));
            if ($dayKey !== '' && !$weeklyMap->has($dayKey)) {
                $weeklyMap->put($dayKey, $det);
            }
        }

        $dailySchMap = $periodSchedule
            ? $periodSchedule->dailyDetails->keyBy(fn ($d) => Carbon::parse($d->date)->format('Y-m-d'))
            : collect();

        $schemeName = $emp->workScheduleScheme?->name
            ?? $emp->workScheduleScheme?->code
            ?? $periodSchedule?->work_scheme
            ?? 'Skema 5-2';

        $deptName        = $emp->department?->name ?? $periodSchedule?->department_name ?? '-';
        $subDeptName     = $emp->subDepartment?->name ?? $periodSchedule?->sub_department_name ?? '-';
        $posName         = $emp->position?->title ?? $emp->position?->name ?? '-';
        $gradeName       = $emp->grade?->name ?? '-';
        $resolvedEmpCode = $empCodeStr ?? (string) $emp->id;

        if (!$attendance) {
            $attendance = EmployeeAttendance::create([
                'period_code'         => $periodCode,
                'employee_id'         => $resolvedEmpCode,
                'nip'                 => $nipStr ?? '-',
                'employee_name'       => $emp->full_name,
                'department_name'     => $deptName,
                'sub_department_name' => $subDeptName,
                'pos_name'            => $posName,
                'grade_name'          => $gradeName,
                'work_scheme'         => $schemeName,
                'total_off_days'      => 0,
                'total_ph_days'       => 0,
                'total_permit_days'   => 0,
                'total_alpha_days'    => 0,
                'total_sick_days'     => 0,
                'total_leave_days'    => 0,
                'total_late_days'     => 0,
                'total_work_days'     => 0,
                'total_period_days'   => $totalDays,
            ]);
        } elseif (!$isHistoricalPeriod) {
            $attendance->update([
                'employee_id'         => $attendance->employee_id ?: $resolvedEmpCode,
                'nip'                 => $nipStr ?? $attendance->nip,
                'employee_name'       => $emp->full_name ?? $attendance->employee_name,
                'department_name'     => $deptName,
                'sub_department_name' => $subDeptName,
                'pos_name'            => $posName,
                'grade_name'          => $gradeName,
                'work_scheme'         => $schemeName,
                'total_period_days'   => $totalDays,
            ]);
        }

        $existingDetailsByDate = EmployeeAttendanceDetail::where('employee_attendance_id', $attendance->id)
            ->get()
            ->keyBy(fn ($d) => Carbon::parse($d->date)->format('Y-m-d'));

        if ($isHistoricalPeriod && $existingDetailsByDate->count() > 0) {
            return;
        }

        $cursor = $startDate->copy();
        $dayNo  = 1;

        while ($cursor->lte($endDate)) {
            $dateStr          = $cursor->format('Y-m-d');
            $dayIdx           = (int) $cursor->format('w');
            $dayName          = $dayNames[$dayIdx] ?? $cursor->format('l');
            $dayOfWeekEnglish = strtolower($cursor->format('l'));

            $weekly   = $weeklyMap->get($dayOfWeekEnglish);
            $dailySch = $dailySchMap->get($dateStr);

            if ($weekly) {
                $rawIn      = $weekly->check_in_time ?: '00:00:00';
                $rawOut     = $weekly->check_out_time ?: '00:00:00';
                $isInactive = ($weekly->is_active === false) || ((int) $weekly->is_active === 0);
                $isLibur    = $isInactive || ($rawIn === '00:00:00' && $rawOut === '00:00:00');

                $defaultStatus = $isLibur ? 'Libur' : 'Berangkat';
                $defaultIn     = $isLibur ? '00:00:00' : $rawIn;
                $defaultOut    = $isLibur ? '00:00:00' : $rawOut;
            } else {
                $isWeekend     = in_array($dayIdx, [0, 6], true);
                $defaultStatus = $isWeekend ? 'Libur' : 'Berangkat';
                $defaultIn     = $isWeekend ? '00:00:00' : '08:00:00';
                $defaultOut    = $isWeekend ? '00:00:00' : '17:00:00';
            }

            $attendanceStatus = $dailySch?->attendance_status ?? $defaultStatus;
            $scheduledIn      = $dailySch?->scheduled_check_in ?? $defaultIn;
            $scheduledOut     = $dailySch?->scheduled_check_out ?? $defaultOut;
            $notes            = $dailySch?->notes ?? ($weekly?->annual_event_name ?: '-');

            /** @var EmployeeAttendanceDetail|null $existingDetail */
            $existingDetail = $existingDetailsByDate->get($dateStr);

            if (!$existingDetail) {
                EmployeeAttendanceDetail::create([
                    'employee_attendance_id' => $attendance->id,
                    'day_no'                 => $dayNo,
                    'day_name'               => $dayName,
                    'date'                   => $dateStr,
                    'attendance_status'      => $attendanceStatus,
                    'scheduled_check_in'     => $scheduledIn,
                    'scheduled_check_out'    => $scheduledOut,
                    'actual_check_in'        => '00:00:00',
                    'actual_check_out'       => '00:00:00',
                    'status'                 => '-',
                    'notes'                  => $notes,
                    'ref'                    => $periodCode,
                ]);
            } elseif ($effectiveOverwrite) {
                $actualIn  = $existingDetail->actual_check_in ?? '00:00:00';
                $rowStatus = $this->evaluateLateStatus($dateStr, $attendanceStatus, $scheduledIn, $actualIn, $periodModel);

                $existingDetail->update([
                    'day_no'              => $dayNo,
                    'day_name'            => $dayName,
                    'attendance_status'   => $attendanceStatus,
                    'scheduled_check_in'  => $scheduledIn,
                    'scheduled_check_out' => $scheduledOut,
                    'status'              => $rowStatus,
                    'notes'               => $notes,
                    'ref'                 => $periodCode,
                ]);
            }

            $cursor->addDay();
            $dayNo++;
        }

        $details = EmployeeAttendanceDetail::where('employee_attendance_id', $attendance->id)->get();

        $attendance->update([
            'total_work_days'   => $details->whereIn('attendance_status', ['Berangkat', 'Masuk', 'Hadir'])->count(),
            'total_off_days'    => $details->where('attendance_status', 'Libur')->count(),
            'total_ph_days'     => $details->whereIn('attendance_status', ['PH', 'Public Holiday'])->count(),
            'total_permit_days' => $details->where('attendance_status', 'Izin')->count(),
            'total_alpha_days'  => $details->whereIn('attendance_status', ['Alfa', 'Alpha'])->count(),
            'total_sick_days'   => $details->where('attendance_status', 'Sakit')->count(),
            'total_leave_days'  => $details->where('attendance_status', 'Cuti')->count(),
            'total_late_days'   => $details->where('status', 'Terlambat')->count(),
            'total_period_days' => $totalDays,
        ]);
    }

    public function index(Request $request)
    {
        $period  = $request->query('period');
        $search  = $request->query('search');
        $dept    = $request->query('dept');
        $subDept = $request->query('sub_dept');
        $perPage = (int) $request->input('per_page', 25);

        if (!empty($period)) {
            $this->syncAttendancesForPeriod((string) $period, false);
        }

        $query = EmployeeAttendance::query();

        if ($period) {
            $periodCodes = collect([$period]);

            $periodModel = Period::where('code', $period)
                ->orWhere('id', $period)
                ->first();

            if (!$periodModel && preg_match('/^\d{4}-\d{2}$/', $period)) {
                $periodModel = Period::where('start_date', 'like', "{$period}%")
                    ->orWhere('end_date', 'like', "{$period}%")
                    ->first();
            }

            if ($periodModel?->code) {
                $periodCodes->push($periodModel->code);
            }

            $codes = $periodCodes->filter()->unique()->values();
            $query->where(function ($q) use ($codes, $period) {
                $q->whereIn('period_code', $codes)
                  ->orWhere('period_code', 'like', "%{$period}%");
            });
        }

        if ($search) {
            $query->where(function ($q) use ($search) {
                $q->where('employee_name', 'like', "%{$search}%")
                  ->orWhere('nip', 'like', "%{$search}%")
                  ->orWhere('employee_id', 'like', "%{$search}%")
                  ->orWhere('department_name', 'like', "%{$search}%");
            });
        }

        if ($dept) {
            $query->where('department_name', $dept);
        }

        if ($subDept) {
            $query->where('sub_department_name', $subDept);
        }

        $paginated = $query->paginate($perPage);

        $mappedItems = collect($paginated->items())->map(function ($item) {
            return [
                'id'              => (string) $item->id,
                'employeeId'      => $item->employee_id ?? '-',
                'nip'             => $item->nip,
                'name'            => $item->employee_name,
                'department'      => $item->department_name ?? '-',
                'subDepartment'   => $item->sub_department_name ?? '-',
                'subDept'         => $item->sub_department_name ?? '-',
                'pos'             => $item->pos_name ?? '-',
                'grade'           => $item->grade_name ?? '-',
                'workScheme'      => $item->work_scheme,
                'totalOffDays'    => (int) $item->total_off_days,
                'totalPhDays'     => (int) $item->total_ph_days,
                'totalPermitDays' => (int) $item->total_permit_days,
                'totalAlphaDays'  => (int) $item->total_alpha_days,
                'totalSickDays'   => (int) $item->total_sick_days,
                'totalLeaveDays'  => (int) $item->total_leave_days,
                'totalLateDays'   => (int) $item->total_late_days,
                'totalWorkDays'   => (int) $item->total_work_days,
                'totalPeriodDays' => (int) $item->total_period_days,
            ];
        });

        return response()->json([
            'success' => true,
            'data'    => $mappedItems,
            'meta'    => [
                'current_page' => $paginated->currentPage(),
                'from'         => $paginated->firstItem(),
                'last_page'    => $paginated->lastPage(),
                'per_page'     => $paginated->perPage(),
                'to'           => $paginated->lastItem(),
                'total'        => $paginated->total(),
            ]
        ]);
    }

    private function findMatchingSchedule(EmployeeAttendance $attendance): ?Schedule
    {
        $query = Schedule::with(['scheduleDetails', 'dailyDetails'])
            ->where('period_code', $attendance->period_code);

        if (!empty($attendance->employee_id)) {
            $emp = Employee::where('employee_id', trim((string) $attendance->employee_id))
                ->orWhere('id', $attendance->employee_id)
                ->first();

            if ($emp) {
                $matched = (clone $query)->where('employee_id', $emp->id)->first();
                if ($matched) {
                    return $matched;
                }
            }
        }

        if (!empty($attendance->nip)) {
            $matched = (clone $query)->where('nip', trim((string) $attendance->nip))->first();
            if ($matched) {
                return $matched;
            }

            $emp = Employee::where('nip', trim((string) $attendance->nip))->first();
            if ($emp) {
                return (clone $query)->where('employee_id', $emp->id)->first();
            }
        }

        return null;
    }

    private function evaluateLateStatus(string $dateStr, string $attendanceStatus, string $scheduledIn, string $actualIn, ?Period $periodModel): string
    {
        $isWorkingDay = in_array($attendanceStatus, ['Berangkat', 'Masuk', 'Hadir'], true);
        if (!$isWorkingDay || empty($actualIn) || $actualIn === '00:00:00' || empty($scheduledIn) || $scheduledIn === '00:00:00') {
            return '-';
        }

        $tolerance = $periodModel?->late_tolerance ?? '00:00:00';
        $tolParts  = array_map('intval', explode(':', $tolerance));
        $tolSecs   = ($tolParts[0] ?? 0) * 3600 + ($tolParts[1] ?? 0) * 60 + ($tolParts[2] ?? 0);

        $limitDt  = Carbon::parse($dateStr . ' ' . $scheduledIn)->addSeconds($tolSecs);
        $actualDt = Carbon::parse($dateStr . ' ' . $actualIn);

        return $actualDt->gt($limitDt) ? 'Terlambat' : 'Tepat Waktu';
    }

    public function show($id)
    {
        $attendance  = EmployeeAttendance::with('details')->findOrFail($id);
        $periodModel = $attendance->period_code
            ? Period::where('code', $attendance->period_code)->first()
            : null;

        if ($periodModel && $periodModel->start_date && $periodModel->end_date) {
            $startDate   = Carbon::parse($periodModel->start_date);
            $endDate     = Carbon::parse($periodModel->end_date);
            $periodLabel = $periodModel->name;
            $dateRange   = $startDate->format('Y-m-d') . ' — ' . $endDate->format('Y-m-d');
            $periodDays  = $startDate->diffInDays($endDate) + 1;
        } else {
            $periodDays  = (int) ($attendance->total_period_days ?: $attendance->details->count() ?: 30);
            $periodLabel = $attendance->period_code ?? '-';
            $dateRange   = "{$attendance->period_code}-01 — {$attendance->period_code}-{$periodDays}";
        }

        $schedule    = $this->findMatchingSchedule($attendance);
        $weeklyMap   = $schedule ? $schedule->scheduleDetails->keyBy('day_of_week') : collect();
        $dailySchMap = $schedule ? $schedule->dailyDetails->keyBy(fn ($d) => Carbon::parse($d->date)->format('Y-m-d')) : collect();

        $jadwalList = $attendance->details->values()->map(function ($d, $idx) use ($weeklyMap, $dailySchMap, $periodModel) {
            $dateStr          = $d->date ? Carbon::parse($d->date)->format('Y-m-d') : '';
            $dayOfWeekEnglish = $dateStr ? strtolower(Carbon::parse($dateStr)->format('l')) : '';
            $weekly           = $dayOfWeekEnglish ? $weeklyMap->get($dayOfWeekEnglish) : null;
            $dailySch         = $dateStr ? $dailySchMap->get($dateStr) : null;

            $attendanceStatus = $dailySch?->attendance_status
                ?? $d->attendance_status
                ?? (($weekly && (int) $weekly->is_active === 0) ? 'Libur' : 'Berangkat');

            $scheduledIn = $dailySch?->scheduled_check_in
                ?? $weekly?->check_in_time
                ?? $d->scheduled_check_in
                ?? '08:00:00';

            $scheduledOut = $dailySch?->scheduled_check_out
                ?? $weekly?->check_out_time
                ?? $d->scheduled_check_out
                ?? '17:00:00';

            $actualIn  = $d->actual_check_in ?? '00:00:00';
            $actualOut = $d->actual_check_out ?? '00:00:00';

            $computedStatus = $dateStr
                ? $this->evaluateLateStatus($dateStr, $attendanceStatus, $scheduledIn, $actualIn, $periodModel)
                : '-';

            return [
                'id'                => (string) $d->id,
                'no'                => $d->day_no ?? ($idx + 1),
                'day'               => $d->day_name,
                'date'              => $dateStr,
                'attendanceStatus'  => $attendanceStatus,
                'scheduledCheckIn'  => $scheduledIn,
                'scheduledCheckOut' => $scheduledOut,
                'actualCheckIn'     => $actualIn,
                'actualCheckOut'    => $actualOut,
                'status'            => $computedStatus,
                'notes'             => $dailySch?->notes ?? ($d->notes ?? '-'),
                'ref'               => $d->ref ?? ($attendance->period_code ?? ''),
            ];
        });

        $schemeName = $schedule?->work_scheme ?? $attendance->work_scheme ?? '-';

        return response()->json([
            'success' => true,
            'karyawanInfo' => [
                'name'            => $attendance->employee_name,
                'nip'             => $attendance->nip,
                'period'          => $periodLabel,
                'dateRange'       => $dateRange,
                'scheme'          => $schemeName,
                'totalPeriodDays' => $periodDays,
                'totalWorkDays'   => (int) $attendance->total_work_days,
                'hoursPerDay'     => 9,
            ],
            'jadwalList' => $jadwalList,
        ]);
    }

    public function update(Request $request, $id)
    {
        $attendance  = EmployeeAttendance::with('details')->findOrFail($id);
        $periodModel = $attendance->period_code
            ? Period::where('code', $attendance->period_code)->first()
            : null;
        $schedule    = $this->findMatchingSchedule($attendance);

        $validated = $request->validate([
            'jadwalList' => 'required|array',
        ]);

        foreach ($validated['jadwalList'] as $row) {
            $detailModel = EmployeeAttendanceDetail::where('id', $row['id'])
                ->where('employee_attendance_id', $id)
                ->first();

            $attendanceStatus = $row['attendanceStatus'] ?? 'Berangkat';
            $scheduledIn      = $row['scheduledCheckIn'] ?? '08:00:00';
            $scheduledOut     = $row['scheduledCheckOut'] ?? '17:00:00';
            $actualIn         = $row['actualCheckIn'] ?? '00:00:00';
            $actualOut        = $row['actualCheckOut'] ?? '00:00:00';
            $notes            = $row['notes'] ?? '-';

            $dateStr = $detailModel?->date
                ? Carbon::parse($detailModel->date)->format('Y-m-d')
                : (!empty($row['date']) ? Carbon::parse($row['date'])->format('Y-m-d') : null);

            $rowStatus = $dateStr
                ? $this->evaluateLateStatus($dateStr, $attendanceStatus, $scheduledIn, $actualIn, $periodModel)
                : '-';

            if ($detailModel) {
                $detailModel->update([
                    'attendance_status'   => $attendanceStatus,
                    'scheduled_check_in'  => $scheduledIn,
                    'scheduled_check_out' => $scheduledOut,
                    'actual_check_in'     => $actualIn,
                    'actual_check_out'    => $actualOut,
                    'status'              => $rowStatus,
                    'notes'               => $notes,
                ]);
            }

            if ($schedule && $dateStr) {
                $parsedDate = Carbon::parse($dateStr);
                ScheduleDailyDetail::updateOrCreate(
                    [
                        'schedule_id' => $schedule->id,
                        'date'        => $dateStr,
                    ],
                    [
                        'day_of_week'         => strtolower($parsedDate->format('l')),
                        'attendance_status'   => $attendanceStatus,
                        'scheduled_check_in'  => $scheduledIn,
                        'scheduled_check_out' => $scheduledOut,
                        'notes'               => ($notes !== '-' && $notes !== '') ? $notes : null,
                    ]
                );
            }
        }

        $details = EmployeeAttendanceDetail::where('employee_attendance_id', $attendance->id)->get();

        $workDays   = $details->whereIn('attendance_status', ['Berangkat', 'Masuk', 'Hadir'])->count();
        $offDays    = $details->where('attendance_status', 'Libur')->count();
        $phDays     = $details->whereIn('attendance_status', ['PH', 'Public Holiday'])->count();
        $permitDays = $details->where('attendance_status', 'Izin')->count();
        $alphaDays  = $details->whereIn('attendance_status', ['Alfa', 'Alpha'])->count();
        $sickDays   = $details->where('attendance_status', 'Sakit')->count();
        $leaveDays  = $details->where('attendance_status', 'Cuti')->count();
        $lateDays   = $details->where('status', 'Terlambat')->count();

        $attendance->update([
            'total_work_days'   => $workDays,
            'total_off_days'    => $offDays,
            'total_ph_days'     => $phDays,
            'total_permit_days' => $permitDays,
            'total_alpha_days'  => $alphaDays,
            'total_sick_days'   => $sickDays,
            'total_leave_days'  => $leaveDays,
            'total_late_days'   => $lateDays,
        ]);

        if ($schedule) {
            $schedule->update([
                'work_days'   => $workDays,
                'off_days'    => $offDays,
                'ph_days'     => $phDays,
                'permit_days' => $permitDays,
                'alpha_days'  => $alphaDays,
                'sick_days'   => $sickDays,
                'leave_days'  => $leaveDays,
                'late_days'   => $lateDays,
            ]);
        }

        return response()->json([
            'success' => true,
            'message' => 'Data Absensi Karyawan berhasil disimpan!',
        ]);
    }

    
}
