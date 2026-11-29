<?php

namespace App\Http\Controllers;

use App\Models\Schedule;
use App\Models\ScheduleDetail;
use App\Models\ScheduleDailyDetail;
use App\Models\Employee;
use App\Models\Period;
use Illuminate\Http\Request;
use Carbon\Carbon;
use App\Exports\InputScheduleExport;
use App\Exports\MyScheduleExport;
use App\Imports\InputScheduleImport;
use App\Exports\EmployeeScheduleDetailExport;
use Maatwebsite\Excel\Facades\Excel;

class InputScheduleController extends Controller
{
    /**
     * Sinkronisasi karyawan & generate jadwal harian Skema 5-2 ke ScheduleDailyDetail untuk periode tertentu.
     *
     * - Periode lama (sudah lewat / is_closed) tidak akan ditimpa jika datanya sudah ada.
     * - Jika $forceOverwrite = false, data harian yang sudah ada tidak ditimpa (editan manual tetap aman).
     * - Jika $forceOverwrite = true, jadwal harian pada periode aktif/mendatang diselaraskan dengan master terbaru.
     */
    public function syncEmployeesForPeriod(string $periodCode, bool $forceOverwrite = false): void
    {
        $periodModel = Period::where('code', $periodCode)
            ->orWhere('id', $periodCode)
            ->first();

        if (!$periodModel || !$periodModel->start_date || !$periodModel->end_date) {
            return;
        }

        $resolvedPeriodCode = (string) ($periodModel->code ?: $periodCode);
        $startDate = Carbon::parse($periodModel->start_date)->startOfDay();
        $endDate   = Carbon::parse($periodModel->end_date)->startOfDay();
        $totalDays = $startDate->diffInDays($endDate) + 1;

        // Cek apakah periode sudah ditutup atau sudah lampau
        $isHistoricalPeriod = (bool) ($periodModel->is_closed ?? false)
            || $endDate->lt(Carbon::today());

        $employees = Employee::with(['department', 'subDepartment', 'workScheduleScheme'])
            ->get();

        foreach ($employees as $emp) {
            $existing = Schedule::with('dailyDetails')
                ->where('employee_id', $emp->id)
                ->where('period_code', $resolvedPeriodCode)
                ->first();

            // Jika periode lama/tertutup dan jadwal karyawan sudah ada, biarkan utuh
            if ($isHistoricalPeriod && $existing && $existing->dailyDetails->count() > 0) {
                continue;
            }

            $schemeName = $emp->workScheduleScheme?->name ?? $emp->workScheduleScheme?->code ?? 'Skema 5-2';
            $deptName   = $emp->department?->name;
            $subName    = $emp->subDepartment?->name;

            $hasExistingDaily = $existing && $existing->dailyDetails->count() > 0;

            // Ambil detail per hari terbaru milik karyawan (lintas baris schedule karyawan tersebut)
            $latestDetails = ScheduleDetail::whereHas('schedule', function ($q) use ($emp) {
                $q->where('employee_id', $emp->id);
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

            $dailyRows = [];
            $cursor = $startDate->copy();
            while ($cursor->lte($endDate)) {
                $dateStr          = $cursor->format('Y-m-d');
                $dow              = (int) $cursor->format('w'); // 0 = Minggu, 6 = Sabtu
                $dayOfWeekEnglish = strtolower($cursor->format('l'));
                $weekly           = $weeklyMap->get($dayOfWeekEnglish);

                if ($weekly) {
                    $rawIn      = $weekly->check_in_time ?: '00:00:00';
                    $rawOut     = $weekly->check_out_time ?: '00:00:00';
                    $isInactive = ($weekly->is_active === false) || ((int) $weekly->is_active === 0);
                    $isLibur    = $isInactive || ($rawIn === '00:00:00' && $rawOut === '00:00:00');

                    $status   = $isLibur ? 'Libur' : 'Berangkat';
                    $schedIn  = $isLibur ? '00:00:00' : $rawIn;
                    $schedOut = $isLibur ? '00:00:00' : $rawOut;
                } else {
                    $isWeekend = ($dow === 0 || $dow === 6);
                    $status    = $isWeekend ? 'Libur' : 'Berangkat';
                    $schedIn   = $isWeekend ? '00:00:00' : '08:00:00';
                    $schedOut  = $isWeekend ? '00:00:00' : '17:00:00';
                }

                $dailyRows[] = [
                    'date'                => $dateStr,
                    'day_of_week'         => $dayOfWeekEnglish,
                    'attendance_status'   => $status,
                    'scheduled_check_in'  => $schedIn,
                    'scheduled_check_out' => $schedOut,
                    'notes'               => $weekly?->annual_event_name ?: null,
                ];

                $cursor->addDay();
            }

            if (!$existing) {
                $existing = Schedule::create([
                    'period_id'               => $periodModel->id,
                    'period_code'             => $resolvedPeriodCode,
                    'employee_id'             => $emp->id,
                    'nip'                     => $emp->nip,
                    'employee_name'           => $emp->full_name,
                    'department_id'           => $emp->department_id,
                    'department_name'         => $deptName,
                    'sub_department_id'       => $emp->sub_department_id,
                    'sub_department_name'     => $subName,
                    'work_schedule_scheme_id' => $emp->work_schedule_scheme_id,
                    'work_scheme'             => $schemeName,
                    'total_days'              => $totalDays,
                    'work_days'               => 0,
                    'off_days'                => 0,
                    'ph_days'                 => 0,
                    'permit_days'             => 0,
                    'alpha_days'              => 0,
                    'sick_days'               => 0,
                    'leave_days'              => 0,
                    'late_days'               => 0,
                    'ref'                     => $resolvedPeriodCode,
                    'is_active'               => (bool) $emp->is_active,
                ]);
            }

            // Jika sudah ada dailyDetails dan tidak forceOverwrite, pakai firstOrCreate agar editan manual tidak tertimpa
            foreach ($dailyRows as $dailyRow) {
                if ($hasExistingDaily && !$forceOverwrite) {
                    ScheduleDailyDetail::firstOrCreate(
                        [
                            'schedule_id' => $existing->id,
                            'date'        => $dailyRow['date'],
                        ],
                        [
                            'day_of_week'         => $dailyRow['day_of_week'],
                            'attendance_status'   => $dailyRow['attendance_status'],
                            'scheduled_check_in'  => $dailyRow['scheduled_check_in'],
                            'scheduled_check_out' => $dailyRow['scheduled_check_out'],
                            'notes'               => $dailyRow['notes'],
                        ]
                    );
                } else {
                    ScheduleDailyDetail::updateOrCreate(
                        [
                            'schedule_id' => $existing->id,
                            'date'        => $dailyRow['date'],
                        ],
                        [
                            'day_of_week'         => $dailyRow['day_of_week'],
                            'attendance_status'   => $dailyRow['attendance_status'],
                            'scheduled_check_in'  => $dailyRow['scheduled_check_in'],
                            'scheduled_check_out' => $dailyRow['scheduled_check_out'],
                            'notes'               => $dailyRow['notes'],
                        ]
                    );
                }
            }

            // Hitung ulang rekap berdasarkan ScheduleDailyDetail aktual yang tersimpan
            $actualDaily = ScheduleDailyDetail::where('schedule_id', $existing->id)->get();
            $offDays     = $actualDaily->where('attendance_status', 'Libur')->count();
            $phDays      = $actualDaily->where('attendance_status', 'PH')->count();
            $permitDays  = $actualDaily->where('attendance_status', 'Izin')->count();
            $leaveDays   = $actualDaily->where('attendance_status', 'Cuti')->count();
            $workDays    = $actualDaily->whereNotIn('attendance_status', ['Libur', 'PH', 'Izin', 'Cuti'])->count();

            $existing->update([
                'period_id'               => $periodModel->id,
                'nip'                     => $emp->nip,
                'employee_name'           => $emp->full_name,
                'department_id'           => $emp->department_id,
                'department_name'         => $deptName,
                'sub_department_id'       => $emp->sub_department_id,
                'sub_department_name'     => $subName,
                'work_schedule_scheme_id' => $emp->work_schedule_scheme_id,
                'work_scheme'             => $schemeName,
                'total_days'              => $totalDays,
                'work_days'               => $workDays,
                'off_days'                => $offDays,
                'ph_days'                 => $phDays,
                'permit_days'             => $permitDays,
                'leave_days'              => $leaveDays,
                'is_active'               => (bool) $emp->is_active,
            ]);
        }

        $this->applyCustomWorkHoursForDateRange(
            $startDate->format('Y-m-d'),
            $endDate->format('Y-m-d')
        );
    }

    /**
     * 1. GET /api/schedule/input-schedule
     */
    public function index(Request $request)
    {
        $period = $request->query('period');

        if (!empty($period)) {
            $this->syncEmployeesForPeriod((string) $period, false);
        }

        $query = Schedule::with(['employee.department', 'employee.subDepartment', 'employee.workScheduleScheme', 'department', 'subDepartment'])
            ->whereNotNull('employee_id');

        if (!empty($period)) {
            $query->where('period_code', $period);
        }

        if ($request->has('search') && !empty($request->search)) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('nip', 'like', "%{$search}%")
                  ->orWhere('employee_name', 'like', "%{$search}%")
                  ->orWhereHas('employee', function ($empQ) use ($search) {
                      $empQ->where('full_name', 'like', "%{$search}%")
                           ->orWhere('nip', 'like', "%{$search}%")
                           ->orWhere('employee_id', 'like', "%{$search}%");
                  });
            });
        }

        $effectiveDeptId = $this->resolveEffectiveDepartmentId($request, $request->query('department_id'));
        if (!empty($effectiveDeptId)) {
            $query->where(function ($q) use ($effectiveDeptId) {
                $q->where('department_id', $effectiveDeptId)
                  ->orWhereHas('employee', function ($empQ) use ($effectiveDeptId) {
                      $empQ->where('department_id', $effectiveDeptId);
                  });
            });
        }

        if ($request->has('sub_department_id') && !empty($request->sub_department_id)) {
            $query->where('sub_department_id', $request->sub_department_id);
        }

        if ($request->has('status') && $request->status !== null && $request->status !== '') {
            $status = filter_var($request->status, FILTER_VALIDATE_BOOLEAN);
            $query->where('is_active', $status);
        }

        $summaryQuery = clone $query;
        $summary = [
            'totalPeriodDays' => (int) $summaryQuery->sum('total_days'),
            'totalWorkDays'   => (int) $summaryQuery->sum('work_days'),
            'totalOffDays'    => (int) $summaryQuery->sum('off_days'),
            'totalPhDays'     => (int) $summaryQuery->sum('ph_days'),
            'totalPermitDays' => (int) $summaryQuery->sum('permit_days'),
            'totalAlphaDays'  => (int) $summaryQuery->sum('alpha_days'),
            'totalLeaveDays'  => (int) $summaryQuery->sum('leave_days'),
            'totalLateDays'   => (int) $summaryQuery->sum('late_days'),
        ];

        $perPage = (int) $request->input('per_page', 25);
        $paginated = $query->latest()->paginate($perPage);

        $mappedItems = collect($paginated->items())->map(function ($sch) {
            return [
                'id'                => (string) $sch->id,
                'periodId'          => $sch->period_code ?? '-',
                'nip'               => $sch->employee?->nip ?? $sch->nip ?? '-',
                'name'              => $sch->employee?->full_name ?? $sch->employee_name ?? '-',
                'department_id'     => $sch->employee?->department_id ?? $sch->department_id,
                'department'        => $sch->employee?->department?->name ?? $sch->department_name ?? $sch->department?->name ?? '-',
                'sub_department_id' => $sch->employee?->sub_department_id ?? $sch->sub_department_id,
                'subDept'           => $sch->employee?->subDepartment?->name ?? $sch->sub_department_name ?? $sch->subDepartment?->name ?? '-',
                'workScheme'        => $sch->employee?->workScheduleScheme?->name ?? $sch->work_scheme ?? 'Skema 5-2',
                'status'            => $sch->is_active ? 'Aktif' : 'Nonaktif',
                'totalDays'         => (int) $sch->total_days,
                'workDays'          => (int) $sch->work_days,
                'offDays'           => (int) $sch->off_days,
                'phDays'            => (int) $sch->ph_days,
                'permitDays'        => (int) $sch->permit_days,
                'alphaDays'         => (int) $sch->alpha_days,
                'leaveDays'         => (int) $sch->leave_days,
                'lateDays'          => (int) $sch->late_days,
                'ref'               => $sch->ref,
            ];
        });

        return response()->json([
            'success' => true,
            'data'    => $mappedItems,
            'summary' => $summary,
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

    /**
     * GET /api/schedule/input-schedule/weekly-hours
     */
    public function getWeeklyHours()
    {
        $schedule = Schedule::with('scheduleDetails')
            ->whereHas('scheduleDetails')
            ->orderByRaw('CASE WHEN period_code IS NULL THEN 0 ELSE 1 END')
            ->orderByDesc('id')
            ->first();

        $defaultHours = [
            'monday'    => '09:00:00',
            'tuesday'   => '09:00:00',
            'wednesday' => '09:00:00',
            'thursday'  => '09:00:00',
            'friday'    => '09:00:00',
            'saturday'  => '00:00:00',
            'sunday'    => '00:00:00',
        ];

        if ($schedule && $schedule->scheduleDetails->count() > 0) {
            foreach ($schedule->scheduleDetails as $detail) {
                $dayKey = strtolower(trim((string) $detail->day_of_week));
                if (isset($defaultHours[$dayKey])) {
                    $defaultHours[$dayKey] = $detail->check_in_time ?? '00:00:00';
                }
            }
        }

        return response()->json([
            'success' => true,
            'data'    => $defaultHours
        ]);
    }

    /**
     * 2. GET /api/schedule/input-schedule/edit/{id}
     */
    public function showDetail(Request $request, $id)
    {
        $schedule = Schedule::with(['employee', 'department', 'subDepartment', 'scheduleDetails', 'dailyDetails'])
            ->findOrFail($id);

        $effectiveDeptId = $this->resolveEffectiveDepartmentId($request);
        $scheduleDeptId  = (string) ($schedule->department_id ?? $schedule->employee?->department_id ?? '');
        if (!empty($effectiveDeptId) && $scheduleDeptId !== $effectiveDeptId) {
            abort(403, 'Anda tidak memiliki akses untuk melihat jadwal departemen lain.');
        }

        $periodCode = $schedule->period_code ?? $request->query('period');
        $periodModel = $periodCode ? Period::where('code', $periodCode)->first() : null;

        if ($periodModel) {
            $startDate   = Carbon::parse($periodModel->start_date);
            $endDate     = Carbon::parse($periodModel->end_date);
            $periodLabel = $periodModel->name;
        } elseif (!empty($periodCode) && str_contains($periodCode, '-')) {
            [$year, $month] = explode('-', $periodCode);
            $startDate   = Carbon::createFromDate((int)$year, (int)$month, 1);
            $endDate     = $startDate->copy()->endOfMonth();
            $periodLabel = $startDate->format('F Y');
        } else {
            $startDate   = Carbon::now()->startOfMonth();
            $endDate     = $startDate->copy()->endOfMonth();
            $periodLabel = $startDate->format('F Y');
        }

        // Ambil detail per hari terbaru milik karyawan untuk fallback jika dailyDetails belum ada
        $latestDetails = ScheduleDetail::whereHas('schedule', function ($q) use ($schedule) {
            $q->where('employee_id', $schedule->employee_id);
        })
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->get();

        $details = collect();
        foreach ($latestDetails as $det) {
            $dayKey = strtolower(trim((string) $det->day_of_week));
            if ($dayKey !== '' && !$details->has($dayKey)) {
                $details->put($dayKey, $det);
            }
        }

        if ($details->isEmpty() && $schedule->scheduleDetails->count() > 0) {
            $details = $schedule->scheduleDetails->keyBy(fn ($item) => strtolower(trim((string) $item->day_of_week)));
        }

        $dailyDetails = $schedule->dailyDetails->keyBy(function ($item) {
            return Carbon::parse($item->date)->format('Y-m-d');
        });

        $actualAttendances = \App\Models\EmployeeAttendanceDetail::whereHas('employeeAttendance', function ($q) use ($schedule, $periodCode) {
            $q->where('nip', trim($schedule->nip))
              ->where('period_code', $periodCode);
        })->get()->keyBy(function ($item) {
            return date('Y-m-d', strtotime($item->date));
        });

        $scheduleList = [];
        $dayNames = ['Minggu', 'Senin', 'Selasa', 'Rabu', 'Kamis', 'Jumat', 'Sabtu'];

        $cursor = $startDate->copy();
        $no = 1;

        while ($cursor->lte($endDate)) {
            $dateStr = $cursor->format('Y-m-d');
            $dayOfWeekIndex = (int) $cursor->format('w');
            $dayName = $dayNames[$dayOfWeekIndex];
            $dayOfWeekEnglish = strtolower($cursor->format('l'));

            $detail = $details->get($dayOfWeekEnglish);
            $dailyDetail = $dailyDetails->get($dateStr);
            $actualLog = $actualAttendances->get($dateStr);

            $isWeekend = ($dayOfWeekIndex === 0 || $dayOfWeekIndex === 6);
            $isLibur = $detail ? (bool) ($detail->is_active === false || (int) $detail->is_active === 0) : $isWeekend;

            $defaultStatus = $isLibur ? 'Libur' : 'Berangkat';
            $status = $dailyDetail?->attendance_status ?? $defaultStatus;

            $checkIn = $dailyDetail?->scheduled_check_in
                ?? ($detail ? $detail->check_in_time : ($isWeekend ? '00:00:00' : '08:00:00'));
            $checkOut = $dailyDetail?->scheduled_check_out
                ?? ($detail ? $detail->check_out_time : ($isWeekend ? '00:00:00' : '17:00:00'));

            $actualCheckIn = $actualLog ? ($actualLog->actual_check_in ?? '00:00:00') : '00:00:00';
            $actualCheckOut = $actualLog ? ($actualLog->actual_check_out ?? '00:00:00') : '00:00:00';

            $scheduleList[] = [
                'id'                => $dailyDetail ? (string) $dailyDetail->id : ($detail ? (string) $detail->id : 'temp_' . $no),
                'no'                => $no,
                'dayName'           => $dayName,
                'date'              => $dateStr,
                'day_of_week'       => $dayOfWeekEnglish,
                'attendanceStatus'  => $status,
                'scheduledCheckIn'  => $checkIn,
                'scheduledCheckOut' => $checkOut,
                'actualCheckIn'     => $actualCheckIn,
                'actualCheckOut'    => $actualCheckOut,
                'notes'             => $dailyDetail?->notes ?? ($actualLog?->notes ?? ($detail?->annual_event_name ?? '-')),
                'ref'               => $schedule->ref ?? $periodCode,
            ];

            $cursor->addDay();
            $no++;
        }

        $totalDaysInPeriod = count($scheduleList);

        return response()->json([
            'success' => true,
            'employeeInfo' => [
                'id'            => $schedule->id,
                'name'          => $schedule->employee?->full_name ?? $schedule->employee_name ?? '-',
                'nip'           => $schedule->employee?->nip ?? $schedule->nip ?? '-',
                'period'        => $periodLabel,
                'dateRange'     => $startDate->format('Y-m-d') . ' — ' . $endDate->format('Y-m-d'),
                'department'    => $schedule->employee?->department?->name ?? $schedule->department_name ?? $schedule->department?->name ?? '-',
                'subDepartment' => $schedule->employee?->subDepartment?->name ?? $schedule->sub_department_name ?? $schedule->subDepartment?->name ?? '-',
                'scheme'        => $schedule->work_scheme ?? 'Skema 5-2',
                'hoursPerDay'   => 9,
                'summary'       => [
                    'totalPeriodDays' => $totalDaysInPeriod,
                    'totalWorkDays'   => collect($scheduleList)->where('attendanceStatus', 'Berangkat')->count(),
                    'totalOffDays'    => collect($scheduleList)->where('attendanceStatus', 'Libur')->count(),
                    'totalPhDays'     => collect($scheduleList)->where('attendanceStatus', 'PH')->count(),
                    'totalPermitDays' => collect($scheduleList)->where('attendanceStatus', 'Izin')->count(),
                    'totalAlphaDays'  => $schedule->alpha_days,
                    'totalLeaveDays'  => collect($scheduleList)->where('attendanceStatus', 'Cuti')->count(),
                    'totalLateDays'   => $schedule->late_days,
                ]
            ],
            'scheduleList' => $scheduleList
        ]);
    }

    public function updateDetail(Request $request, $id)
    {
        $schedule = Schedule::with('employee')->findOrFail($id);

        $effectiveDeptId = $this->resolveEffectiveDepartmentId($request);
        $scheduleDeptId  = (string) ($schedule->department_id ?? $schedule->employee?->department_id ?? '');
        if (!empty($effectiveDeptId) && $scheduleDeptId !== $effectiveDeptId) {
            abort(403, 'Anda tidak memiliki akses untuk mengubah jadwal departemen lain.');
        }

        $validated = $request->validate([
            'scheduleList' => 'required|array',
        ]);

        $scheduleList = $validated['scheduleList'];
        $workDays   = 0;
        $offDays    = 0;
        $phDays     = 0;
        $permitDays = 0;
        $leaveDays  = 0;

        foreach ($scheduleList as $item) {
            $parsedDate = Carbon::parse($item['date']);
            $dateStr    = $parsedDate->format('Y-m-d');
            $dayOfWeek  = $item['day_of_week'] ?? strtolower($parsedDate->format('l'));
            $status     = $item['attendanceStatus'] ?? 'Berangkat';

            if ($status === 'Libur') {
                $offDays++;
            } elseif ($status === 'PH') {
                $phDays++;
            } elseif ($status === 'Izin') {
                $permitDays++;
            } elseif ($status === 'Cuti') {
                $leaveDays++;
            } else {
                $workDays++;
            }

            ScheduleDailyDetail::updateOrCreate(
                [
                    'schedule_id' => $schedule->id,
                    'date'        => $dateStr,
                ],
                [
                    'day_of_week'         => $dayOfWeek,
                    'attendance_status'   => $status,
                    'scheduled_check_in'  => $item['scheduledCheckIn'] ?? '00:00:00',
                    'scheduled_check_out' => $item['scheduledCheckOut'] ?? '00:00:00',
                    'notes'               => (isset($item['notes']) && $item['notes'] !== '-') ? $item['notes'] : null,
                ]
            );
        }

        $schedule->update([
            'work_days'   => $workDays,
            'off_days'    => $offDays,
            'ph_days'     => $phDays,
            'permit_days' => $permitDays,
            'leave_days'  => $leaveDays,
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Jadwal harian karyawan berhasil diperbarui.',
            'data'    => $schedule
        ]);
    }

    /**
     * 4. POST /api/schedule/input-schedule/weekly-hours
     */
    public function setWeeklyHours(Request $request)
    {
        $validated = $request->validate([
            'monday'    => 'required',
            'tuesday'   => 'required',
            'wednesday' => 'required',
            'thursday'  => 'required',
            'friday'    => 'required',
            'saturday'  => 'required',
            'sunday'    => 'required',
        ]);

        $days = ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'];

        $effectiveDeptId = $this->resolveEffectiveDepartmentId($request);
        $schedules = !empty($effectiveDeptId)
            ? Schedule::where(function ($q) use ($effectiveDeptId) {
                $q->where('department_id', $effectiveDeptId)
                  ->orWhereHas('employee', function ($empQ) use ($effectiveDeptId) {
                      $empQ->where('department_id', $effectiveDeptId);
                  });
            })->get()
            : Schedule::all();

        foreach ($schedules as $schedule) {
            foreach ($days as $day) {
                $dayInput = $request->input($day);

                if (is_string($dayInput)) {
                    $checkIn = $dayInput;
                    $checkOut = ($checkIn === '00:00:00') ? '00:00:00' : '17:00:00';
                } else {
                    $checkIn = $dayInput['check_in_time'] ?? '00:00:00';
                    $checkOut = $dayInput['check_out_time'] ?? '00:00:00';
                }

                $isLibur = ($checkIn === '00:00:00' && $checkOut === '00:00:00');

                ScheduleDetail::updateOrCreate(
                    [
                        'schedule_id' => $schedule->id,
                        'day_of_week' => $day,
                    ],
                    [
                        'check_in_time'  => $checkIn,
                        'check_out_time' => $checkOut,
                        'is_active'      => !$isLibur,
                    ]
                );
            }
        }

        return response()->json([
            'success' => true,
            'message' => 'Jam kerja mingguan global berhasil diterapkan ke seluruh karyawan.'
        ]);
    }

    /**
     * 5. POST /api/schedule/input-schedule/import
     */
    public function import(Request $request)
    {
        $request->validate([
            'file'   => 'required|mimes:xlsx,xls,csv',
            'period' => 'nullable|string',
        ]);

        try {
            $period        = $request->input('period');
            $allowedDeptId = $this->resolveEffectiveDepartmentId($request);

            Excel::import(new InputScheduleImport($period, $allowedDeptId), $request->file('file'));

            return response()->json([
                'success' => true,
                'message' => 'Data jadwal kehadiran berhasil diimport.'
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Gagal mengimport data: ' . $e->getMessage()
            ], 422);
        }
    }

    /**
     * 6. GET /api/schedule/input-schedule/export
     */
    public function export(Request $request)
    {
        $period        = $request->query('period');
        $search        = $request->query('search');
        $departmentId  = $this->resolveEffectiveDepartmentId($request, $request->query('department_id'));
        $subDeptId     = $request->query('sub_department_id');
        $status        = $request->query('status');

        $fileName = 'schedule-period-' . ($period ?? 'all') . '.xlsx';

        return Excel::download(
            new InputScheduleExport($period, $search, $departmentId, $subDeptId, $status),
            $fileName
        );
    }

    /**
     * 8. GET /api/schedule/jadwalku
     */
    public function getMySchedule(Request $request)
    {
        $defaultPeriod = Period::where('is_active', true)->orderBy('start_date')->value('code') ?? '220001';
        $period = $request->query('period', $defaultPeriod);

        if (!empty($period)) {
            $this->syncEmployeesForPeriod((string) $period, false);
        }

        $query = Schedule::with(['employee.department', 'employee.subDepartment', 'employee.grade', 'dailyDetails'])
            ->where('period_code', $period);

        if ($request->has('search') && !empty($request->search)) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('nip', 'like', "%{$search}%")
                  ->orWhere('employee_name', 'like', "%{$search}%")
                  ->orWhereHas('employee', function ($empQ) use ($search) {
                      $empQ->where('full_name', 'like', "%{$search}%")
                           ->orWhere('nip', 'like', "%{$search}%")
                           ->orWhere('employee_id', 'like', "%{$search}%");
                  });
            });
        }

        $requestedDept = $request->query('department_id', $request->query('dept'));
        $effectiveDeptId = $this->resolveEffectiveDepartmentId($request, $requestedDept);

        if (!empty($effectiveDeptId)) {
            $query->where(function ($q) use ($effectiveDeptId) {
                $q->where('department_id', $effectiveDeptId)
                  ->orWhereHas('employee', function ($empQ) use ($effectiveDeptId) {
                      $empQ->where('department_id', $effectiveDeptId);
                  });
            });
        }

        if ($request->has('sub_department') && !empty($request->sub_department)) {
            $subDept = $request->sub_department;
            $query->where(function ($q) use ($subDept) {
                $q->where('sub_department_name', $subDept)
                  ->orWhereHas('subDepartment', function ($subQ) use ($subDept) {
                      $subQ->where('name', $subDept);
                  });
            });
        }

        if ($request->has('grade') && !empty($request->grade)) {
            $grade = $request->grade;
            $query->whereHas('employee.grade', function ($q) use ($grade) {
                $q->where('name', $grade);
            });
        }

        $perPage = (int) $request->input('per_page', 25);
        $paginated = $query->latest()->paginate($perPage);

        $mappedItems = collect($paginated->items())->map(function ($sch) use ($period) {
            $daily = $sch->dailyDetails ?? collect();

            if ($daily->count() > 0) {
                $offDays    = $daily->where('attendance_status', 'Libur')->count();
                $phDays     = $daily->where('attendance_status', 'PH')->count();
                $permitDays = $daily->where('attendance_status', 'Izin')->count();
                $leaveDays  = $daily->where('attendance_status', 'Cuti')->count();
                $workDays   = $daily->whereNotIn('attendance_status', ['Libur', 'PH', 'Izin', 'Cuti'])->count();
                $totalDays  = $daily->count();
            } else {
                $offDays    = (int) $sch->off_days;
                $phDays     = (int) $sch->ph_days;
                $permitDays = (int) $sch->permit_days;
                $leaveDays  = (int) $sch->leave_days;
                $workDays   = (int) $sch->work_days;
                $totalDays  = (int) $sch->total_days;
            }

            return [
                'id'             => (string) $sch->id,
                'employee_id'    => $sch->employee?->employee_id ?? '-',
                'period'         => $period,
                'nip'            => $sch->employee?->nip ?? $sch->nip ?? '-',
                'name'           => $sch->employee?->full_name ?? $sch->employee_name ?? '-',
                'department_id'  => $sch->department_id ?? $sch->employee?->department_id,
                'department'     => $sch->department_name ?? $sch->department?->name ?? $sch->employee?->department?->name ?? '-',
                'sub_department' => $sch->sub_department_name ?? $sch->subDepartment?->name ?? '-',
                'grade'          => $sch->employee?->grade?->name ?? 'Officer',
                'off_days'       => $offDays,
                'ph_days'        => $phDays,
                'permit_days'    => $permitDays,
                'alpha_days'     => (int) $sch->alpha_days,
                'sick_days'      => 0,
                'leave_days'     => $leaveDays,
                'late_days'      => (int) $sch->late_days,
                'work_days'      => $workDays,
                'total_days'     => $totalDays,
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
            ],
        ]);
    }

    /**
     * 9. POST /api/schedule/jadwalku/export
     */
    public function exportMySchedule(Request $request)
    {
        $defaultPeriod = Period::where('is_active', true)->orderBy('start_date')->value('code') ?? '220001';
        $period        = $request->input('period', $defaultPeriod);
        $selectedIds   = $request->input('ids', []);
        $search        = $request->input('search');
        $requestedDept = $request->input('department_id', $request->input('dept'));
        $departmentId  = $this->resolveEffectiveDepartmentId($request, $requestedDept);
        $subDepartment = $request->input('sub_department');
        $grade         = $request->input('grade');

        $fileName = "rekap-jadwalku-period-{$period}.xlsx";

        return Excel::download(
            new MyScheduleExport(
                $period,
                $selectedIds,
                $search,
                $departmentId,
                $subDepartment,
                $grade
            ),
            $fileName
        );
    }

    /**
     * 10. GET /api/schedule/jadwalku/{id}/export
     */
    public function exportEmployeeSchedule(Request $request, $id)
    {
        $schedule = Schedule::with(['employee', 'department', 'subDepartment', 'scheduleDetails'])
            ->findOrFail($id);

        $periodCode = $request->query('period') ?: ($schedule->period_code ?? 'periode');
        $empCode    = preg_replace('/[^A-Za-z0-9_-]/', '_', (string) (
            $schedule->employee?->employee_id
            ?? $schedule->nip
            ?? $schedule->employee_id
            ?? $schedule->id
        ));

        $fileName = "rekap-jadwal-{$empCode}-period-{$periodCode}.xlsx";

        return Excel::download(
            new EmployeeScheduleDetailExport($schedule, $periodCode),
            $fileName
        );
    }

    private function isHrUser($user): bool
    {
        if (!$user) {
            return false;
        }

        $user->loadMissing('department');
        $deptRelation = $user->getRelationValue('department');

        $deptCode = strtoupper(trim((string) (is_object($deptRelation) ? ($deptRelation->code ?? '') : '')));
        $deptName = strtolower(trim((string) (
            is_object($deptRelation)
                ? ($deptRelation->name ?? '')
                : ($user->getRawOriginal('department') ?? '')
        )));

        return $deptCode === 'DP002'
            || in_array($deptName, ['hr', 'hrd', 'hr management', 'human resource', 'human resources'], true)
            || (bool) ($user->is_hr ?? false);
    }

    private function resolveEffectiveDepartmentId(Request $request, $requestedDeptId = null): ?string
    {
        $user = $request->user();

        if (!$this->isHrUser($user)) {
            $userDeptId = $user?->department_id;
            return $userDeptId !== null && $userDeptId !== '' ? (string) $userDeptId : '-1';
        }

        return $requestedDeptId !== null && $requestedDeptId !== '' ? (string) $requestedDeptId : null;
    }


    /**
     * Terapkan aturan CustomWorkHour yang aktif ke ScheduleDailyDetail pada rentang tanggal & skema yang cocok.
     * Tidak menyentuh periode yang sudah ditutup (is_closed).
     */
    public function applyCustomWorkHoursForDateRange(string $startDateStr, string $endDateStr, ?string $targetScheme = null): void
    {
        $rangeStart = Carbon::parse($startDateStr)->startOfDay();
        $rangeEnd   = Carbon::parse($endDateStr)->startOfDay();

        $activeCustoms = \App\Models\CustomWorkHour::where('is_active', true)
            ->whereDate('start_date', '<=', $rangeEnd->format('Y-m-d'))
            ->whereDate('end_date', '>=', $rangeStart->format('Y-m-d'))
            ->when($targetScheme, function ($q) use ($targetScheme) {
                $q->where('work_scheme', $targetScheme);
            })
            ->orderByDesc('id')
            ->get();

        // Cari semua Schedule yang tanggal periodenya beririsan dengan rentang dan belum ditutup
        $schedules = Schedule::with('dailyDetails')
            ->whereHas('period', function ($q) use ($rangeStart, $rangeEnd) {
                $q->where(function ($sub) {
                    $sub->where('is_closed', false)->orWhereNull('is_closed');
                })
                ->whereDate('start_date', '<=', $rangeEnd->format('Y-m-d'))
                ->whereDate('end_date', '>=', $rangeStart->format('Y-m-d'));
            })
            ->get();

        foreach ($schedules as $schedule) {
            $schScheme = (string) ($schedule->work_scheme ?? '');
            $updatedAny = false;

            foreach ($schedule->dailyDetails as $daily) {
                if ($daily->attendance_status === 'Libur') {
                    continue;
                }

                $dailyDateStr = Carbon::parse($daily->date)->format('Y-m-d');
                if ($dailyDateStr < $rangeStart->format('Y-m-d') || $dailyDateStr > $rangeEnd->format('Y-m-d')) {
                    continue;
                }

                $matchedCustom = $activeCustoms->first(function ($c) use ($dailyDateStr, $schScheme) {
                    $cStart = Carbon::parse($c->start_date)->format('Y-m-d');
                    $cEnd   = Carbon::parse($c->end_date)->format('Y-m-d');
                    $inRange = ($dailyDateStr >= $cStart && $dailyDateStr <= $cEnd);
                    if (!$inRange) {
                        return false;
                    }
                    // Cocokkan nama skema (misal "5-2" cocok dengan "Skema 5-2" atau sebaliknya)
                    $normCustom = strtolower(preg_replace('/^skema\s*/i', '', trim((string) $c->work_scheme)));
                    $normSch    = strtolower(preg_replace('/^skema\s*/i', '', trim($schScheme)));
                    return $normCustom === $normSch || strtolower(trim((string) $c->work_scheme)) === strtolower(trim($schScheme));
                });

                if ($matchedCustom && !empty($matchedCustom->clock_in)) {
                    $newIn = $matchedCustom->clock_in;
                    $newOut = $daily->scheduled_check_out;
                    if (
                        !empty($daily->scheduled_check_in)
                        && $daily->scheduled_check_in !== '00:00:00'
                        && !empty($daily->scheduled_check_out)
                        && $daily->scheduled_check_out !== '00:00:00'
                    ) {
                        try {
                            $oldInCarbon     = Carbon::createFromFormat('H:i:s', substr($daily->scheduled_check_in, 0, 8));
                            $oldOutCarbon    = Carbon::createFromFormat('H:i:s', substr($daily->scheduled_check_out, 0, 8));
                            $durationMinutes = max(0, $oldInCarbon->diffInMinutes($oldOutCarbon, false));
                            $newInCarbon     = Carbon::createFromFormat('H:i:s', substr($newIn, 0, 8));
                            $newOut          = $newInCarbon->copy()->addMinutes($durationMinutes > 0 ? $durationMinutes : 540)->format('H:i:s');
                        } catch (\Exception $e) {
                            $newOut = $daily->scheduled_check_out;
                        }
                    }

                    $customDesc = trim((string) ($matchedCustom->description ?? ''));
                    $currentNotes = trim((string) ($daily->notes ?? ''));
                    $nextNotes = $daily->notes;

                    if ($customDesc !== '' && ($currentNotes === '' || $currentNotes === '-')) {
                        $nextNotes = $customDesc;
                    }

                    $daily->update([
                        'scheduled_check_in'  => $newIn,
                        'scheduled_check_out' => $newOut,
                        'notes'               => $nextNotes,
                    ]);
                    $updatedAny = true;
                }
            }

            if ($updatedAny) {
                $actualDaily = ScheduleDailyDetail::where('schedule_id', $schedule->id)->get();
                $schedule->update([
                    'work_days'   => $actualDaily->whereNotIn('attendance_status', ['Libur', 'PH', 'Izin', 'Cuti'])->count(),
                    'off_days'    => $actualDaily->where('attendance_status', 'Libur')->count(),
                    'ph_days'     => $actualDaily->where('attendance_status', 'PH')->count(),
                    'permit_days' => $actualDaily->where('attendance_status', 'Izin')->count(),
                    'leave_days'  => $actualDaily->where('attendance_status', 'Cuti')->count(),
                ]);
            }
        }
    }

    
}