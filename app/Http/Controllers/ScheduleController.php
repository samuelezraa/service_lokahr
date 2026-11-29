<?php

namespace App\Http\Controllers;

use App\Models\Schedule;
use App\Models\ScheduleDetail;
use App\Models\Department;
use App\Models\SubDepartment;
use App\Models\Employee;
use App\Models\Period;
use Illuminate\Http\Request;
use Carbon\Carbon;
use Maatwebsite\Excel\Facades\Excel;
use App\Exports\ScheduleExport;
use App\Imports\ScheduleImport;
use App\Exports\ScheduleSampleExport;

class ScheduleController extends Controller
{
    public function index(Request $request)
    {
        // 1. Bersihkan jadwal karyawan yang skema kerjanya sudah bukan Skema 5-2 atau statusnya tidak aktif
        $inactiveOrNonFiveTwoEmployeeIds = Employee::with('workScheduleScheme')
            ->get()
            ->filter(fn (Employee $emp) => !(bool) $emp->is_active || !$emp->isFiveTwoScheme())
            ->pluck('id');

        if ($inactiveOrNonFiveTwoEmployeeIds->isNotEmpty()) {
            Schedule::whereIn('employee_id', $inactiveOrNonFiveTwoEmployeeIds)->delete();
        }

        // 2. Sinkronisasi karyawan aktif berskema 5-2 yang belum memiliki baris di schedules atau datanya belum sinkron
        $activeFiveTwoEmployees = Employee::with(['department', 'subDepartment', 'workScheduleScheme'])
            ->where('is_active', true)
            ->get()
            ->filter(fn (Employee $emp) => $emp->isFiveTwoScheme());

        foreach ($activeFiveTwoEmployees as $emp) {
            $existing = Schedule::where('employee_id', $emp->id)->first();
            if (
                !$existing ||
                $existing->employee_name !== $emp->full_name ||
                $existing->nip !== $emp->nip ||
                (int) $existing->department_id !== (int) $emp->department_id ||
                (int) $existing->sub_department_id !== (int) $emp->sub_department_id ||
                (int) $existing->work_schedule_scheme_id !== (int) $emp->work_schedule_scheme_id ||
                (bool) $existing->is_active !== true
            ) {
                $emp->syncToSchedule();
            }
        }

        // 3. Ambil hanya jadwal aktif milik karyawan aktif yang skema kerjanya Skema 5-2
        $query = Schedule::with([
            'scheduleDetails',
            'scheduleSchemes.workScheduleScheme',
            'employee.department',
            'employee.subDepartment',
            'employee.workScheduleScheme',
            'department',
            'subDepartment'
        ])
            ->whereNotNull('employee_id')
            ->where('is_active', true)
            ->whereHas('employee', function ($empQ) {
                $empQ->where('is_active', true);
            })
            ->whereHas('employee.workScheduleScheme', function ($schemeQ) {
                $schemeQ->where('name', 'like', '%5-2%')
                        ->orWhere('code', 'like', '%5-2%')
                        ->orWhere('name', 'like', '%52%');
            });

        if ($request->has('search') && !empty($request->search)) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('nip', 'like', "%{$search}%")
                  ->orWhere('employee_name', 'like', "%{$search}%")
                  ->orWhereHas('employee', function ($empQ) use ($search) {
                      $empQ->where('employee_id', 'like', "%{$search}%")
                           ->orWhere('full_name', 'like', "%{$search}%")
                           ->orWhere('nip', 'like', "%{$search}%");
                  });
            });
        }

        if ($request->has('department_id') && !empty($request->department_id)) {
            $query->where('department_id', $request->department_id);
        }

        if ($request->has('sub_department_id') && !empty($request->sub_department_id)) {
            $query->where('sub_department_id', $request->sub_department_id);
        }

        $perPage = $request->input('per_page', 25);
        $schedules = $query->latest()->paginate($perPage);

        $mappedItems = collect($schedules->items())->map(function ($sch) {
            $schData = $sch->toArray();

            $employeeCode = $sch->employee?->employee_id ?? $sch->nip ?? '-';
            $latestName   = $sch->employee?->full_name ?? $sch->employee_name ?? '-';

            $schData['employee_id_code']    = $employeeCode;
            $schData['display_id']          = $employeeCode;
            $schData['employee_name']       = $latestName;
            $schData['name']                = $latestName;
            $schData['department_name']     = $sch->employee?->department?->name ?? $sch->department?->name ?? $sch->department_name;
            $schData['sub_department_name'] = $sch->employee?->subDepartment?->name ?? $sch->subDepartment?->name ?? $sch->sub_department_name;
            $schData['is_active']           = true;
            return $schData;
        });

        return response()->json([
            'success' => true,
            'data'    => $mappedItems,
            'meta'    => [
                'current_page' => $schedules->currentPage(),
                'from'         => $schedules->firstItem(),
                'last_page'    => $schedules->lastPage(),
                'per_page'     => $schedules->perPage(),
                'to'           => $schedules->lastItem(),
                'total'        => $schedules->total(),
            ]
        ]);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'employee_name'     => 'nullable|string|max:255',
            'employee_id'       => 'nullable|exists:employees,id',
            'department_id'     => 'nullable|exists:departments,id',
            'sub_department_id' => 'nullable|exists:sub_departments,id',
            'is_active'         => 'boolean',
        ]);

        $schedule = Schedule::create($validated);

        return response()->json([
            'success' => true,
            'message' => 'Schedule created successfully',
            'data'    => $schedule
        ], 201);
    }

    public function show($id)
    {
        $schedule = Schedule::with([
            'scheduleDetails',
            'scheduleSchemes.workScheduleScheme',
            'employee',
            'department',
            'subDepartment'
        ])->findOrFail($id);

        return response()->json([
            'success' => true,
            'data'    => $schedule
        ]);
    }

    public function update(Request $request, $id)
    {
        $schedule = Schedule::findOrFail($id);

        // 1. Validasi field induk & payload mingguan 7 hari
        $validated = $request->validate([
            'employee_name'     => 'sometimes|nullable|string|max:255',
            'department_id'     => 'sometimes|nullable|exists:departments,id',
            'sub_department_id' => 'sometimes|nullable|exists:sub_departments,id',
            'is_active'         => 'boolean',
            'monday'            => 'nullable|array',
            'tuesday'           => 'nullable|array',
            'wednesday'         => 'nullable|array',
            'thursday'          => 'nullable|array',
            'friday'            => 'nullable|array',
            'saturday'          => 'nullable|array',
            'sunday'            => 'nullable|array',
        ]);

        // 2. Update data jadwal induk
        $schedule->update($validated);

        // 3. Kumpulkan perubahan rincian jam kerja 7 hari
        $days = ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'];
        $weeklyUpdates = [];

        foreach ($days as $day) {
            if ($request->has($day) && is_array($request->$day)) {
                $dayData = $request->$day;

                $status   = $dayData['status'] ?? 'Berangkat';
                $checkIn  = $dayData['check_in_time'] ?? '00:00:00';
                $checkOut = $dayData['check_out_time'] ?? '00:00:00';
                $isDayOff = ($status === 'Libur');

                $weeklyUpdates[$day] = [
                    'check_in_time'  => $checkIn,
                    'check_out_time' => $checkOut,
                    'is_active'      => !$isDayOff,
                ];
            }
        }

        // Terapkan ke schedule target dan schedule lain milik karyawan yang sama
        $targetSchedules = collect([$schedule]);
        if (!empty($schedule->employee_id)) {
            $relatedSchedules = Schedule::where('employee_id', $schedule->employee_id)
                ->where('id', '!=', $schedule->id)
                ->get();
            $targetSchedules = $targetSchedules->merge($relatedSchedules);
        }

        foreach ($targetSchedules as $targetSch) {
            foreach ($weeklyUpdates as $day => $detailPayload) {
                ScheduleDetail::updateOrCreate(
                    [
                        'schedule_id' => $targetSch->id,
                        'day_of_week' => $day,
                    ],
                    $detailPayload
                );
            }
        }

        // 4. Sinkronkan ulang hanya periode aktif / mendatang (bukan periode lama atau yang sudah ditutup)
        if (!empty($schedule->employee_id) && count($weeklyUpdates) > 0) {
            $periodCodes = Schedule::where('employee_id', $schedule->employee_id)
                ->whereNotNull('period_code')
                ->where('period_code', '!=', '')
                ->pluck('period_code')
                ->unique();

            $activePeriodCodes = Period::whereIn('code', $periodCodes)
                ->where(function ($q) {
                    $q->where('is_closed', false)->orWhereNull('is_closed');
                })
                ->whereDate('end_date', '>=', Carbon::today())
                ->pluck('code');

            $inputScheduleController = app(InputScheduleController::class);
            $attendanceController    = app(EmployeeAttendanceController::class);
            foreach ($activePeriodCodes as $pCode) {
                $inputScheduleController->syncEmployeesForPeriod((string) $pCode, true);
                $attendanceController->syncAttendancesForPeriod((string) $pCode, true);
            }
        }

        return response()->json([
            'success' => true,
            'message' => 'Schedule updated successfully',
            'data'    => $schedule->load([
                'scheduleDetails',
                'scheduleSchemes.workScheduleScheme',
                'employee',
                'department',
                'subDepartment'
            ])
        ]);
    }

    public function destroy($id)
    {
        $schedule = Schedule::findOrFail($id);
        $schedule->delete();

        return response()->json([
            'success' => true,
            'message' => 'Schedule deleted successfully'
        ]);
    }

    public function export(Request $request)
    {
        $selectedIds = $request->query('selectedIds');
        $idsArray = $selectedIds ? explode(',', $selectedIds) : [];

        $filters = [
            'search'            => $request->query('search'),
            'department_id'     => $request->query('department_id'),
            'sub_department_id' => $request->query('sub_department_id'),
            'status'            => true,
        ];

        return Excel::download(
            new ScheduleExport($idsArray, $filters),
            'Jam_Kerja_Skema_5-2_' . date('Y-m-d') . '.xlsx'
        );
    }

    public function import(Request $request)
    {
        $request->validate([
            'file' => [
                'required',
                'file',
                'max:5120',
                'mimes:xlsx,xls,csv,txt',
            ],
        ], [
            'file.required' => 'File import wajib dipilih.',
            'file.mimes'    => 'Format file harus berupa xlsx, xls, atau csv.',
            'file.max'      => 'Ukuran file maksimal 5MB.',
        ]);

        try {
            Excel::import(new ScheduleImport(), $request->file('file'));

            return response()->json([
                'success' => true,
                'message' => 'Data jam kerja berhasil diimpor.',
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }
    }
}