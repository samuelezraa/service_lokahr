<?php

namespace App\Http\Controllers;

use App\Models\Department;
use App\Models\Employee;
use App\Models\Period;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class DashboardController extends Controller
{
    public function getStats(Request $request)
    {
        $startDate = $request->query('start_date');
        $endDate   = $request->query('end_date');
        $period    = $request->query('period');

        if ($period && (!$startDate || !$endDate)) {
            $periodObj = Period::where('code', $period)->orWhere('id', $period)->first();
            if ($periodObj) {
                $startDate = $startDate ?? Carbon::parse($periodObj->start_date)->format('Y-m-d');
                $endDate   = $endDate   ?? Carbon::parse($periodObj->end_date)->format('Y-m-d');
            }
        }

        $user     = $request->user();
        $deptId   = $user?->department_id;
        $rawDept  = $user?->getRawOriginal('department');
        $deptName = is_object($user?->getRelationValue('department'))
            ? ($user->getRelationValue('department')->name ?? '')
            : (is_string($rawDept) ? $rawDept : '');
        $deptCode = is_object($user?->getRelationValue('department'))
            ? strtoupper((string) ($user->getRelationValue('department')->code ?? ''))
            : strtoupper((string) ($user?->department_code ?? ''));

        $upperDeptName = strtoupper(trim((string) $deptName));
        $upperRole     = strtoupper(trim((string) ($user?->role ?? '')));

        $isHrOrIt = in_array($deptCode, ['DP001', 'DP002'], true)
            || in_array($upperDeptName, ['HR', 'HRD', 'HR MANAGEMENT', 'HUMAN RESOURCE', 'HUMAN RESOURCES', 'IT', 'INFORMATION TECHNOLOGY', 'TEKNOLOGI INFORMASI'], true)
            || in_array($upperRole, ['HR', 'HRD', 'IT'], true)
            || in_array((string) $deptId, ['1', '2'], true);

        $restrictToUserDept = ! $isHrOrIt && $user !== null;

        $resolvedDeptId   = $deptId;
        $resolvedDeptName = trim((string) $deptName);

        if ($restrictToUserDept && ! $resolvedDeptId && $resolvedDeptName !== '') {
            $matchedDept = Department::whereRaw('LOWER(name) = ?', [strtolower($resolvedDeptName)])
                ->orWhereRaw('LOWER(code) = ?', [strtolower($resolvedDeptName)])
                ->first();
            if ($matchedDept) {
                $resolvedDeptId   = $matchedDept->id;
                $resolvedDeptName = $matchedDept->name;
            }
        }

        // 1. Statistik Karyawan Aktif & Non Aktif
        $employeeQuery = DB::table('employees');
        if ($restrictToUserDept) {
            if ($resolvedDeptId) {
                $employeeQuery->where('department_id', $resolvedDeptId);
            } else {
                $employeeQuery->whereRaw('1 = 0');
            }
        }

        $employeeStats = $employeeQuery
            ->selectRaw('SUM(CASE WHEN is_active = 1 THEN 1 ELSE 0 END) as active_count')
            ->selectRaw('SUM(CASE WHEN is_active = 0 THEN 1 ELSE 0 END) as inactive_count')
            ->first();

        $present = 0;
        $late    = 0;
        $sick    = 0;
        $alpha   = 0;

        // 2. Statistik Kehadiran dari employee_attendance_details
        try {
            $parentTable = Schema::hasTable('employee_attendances')
                ? 'employee_attendances'
                : (Schema::hasTable('employee_attendance') ? 'employee_attendance' : null);

            if (Schema::hasTable('employee_attendance_details') && $parentTable) {
                $detailQuery = DB::table('employee_attendance_details as d')
                    ->join("{$parentTable} as a", 'd.employee_attendance_id', '=', 'a.id');

                if ($startDate && $endDate) {
                    $detailQuery->whereBetween('d.date', [$startDate, $endDate]);
                }

                if ($restrictToUserDept) {
                    $deptEmployeeNips = $resolvedDeptId
                        ? Employee::where('department_id', $resolvedDeptId)
                            ->pluck('nip')
                            ->filter()
                            ->map(fn ($n) => strtolower(trim((string) $n)))
                            ->unique()
                            ->values()
                        : collect();

                    $hasParentDeptId   = Schema::hasColumn($parentTable, 'department_id');
                    $hasParentDeptName = Schema::hasColumn($parentTable, 'department_name');
                    $hasParentNip      = Schema::hasColumn($parentTable, 'nip');

                    $detailQuery->where(function ($q) use ($resolvedDeptId, $resolvedDeptName, $deptEmployeeNips, $hasParentDeptId, $hasParentDeptName, $hasParentNip) {
                        $hasCondition = false;
                        if ($resolvedDeptId && $hasParentDeptId) {
                            $q->where('a.department_id', $resolvedDeptId);
                            $hasCondition = true;
                        }
                        if ($resolvedDeptName !== '' && $hasParentDeptName) {
                            $q->{$hasCondition ? 'orWhere' : 'where'}('a.department_name', $resolvedDeptName);
                            $hasCondition = true;
                        }
                        if ($hasParentNip && $deptEmployeeNips->isNotEmpty()) {
                            $q->{$hasCondition ? 'orWhereIn' : 'whereIn'}(DB::raw('LOWER(TRIM(a.nip))'), $deptEmployeeNips);
                            $hasCondition = true;
                        }
                        if (! $hasCondition) {
                            $q->whereRaw('1 = 0');
                        }
                    });
                }

                $rows = (clone $detailQuery)
                    ->select(
                        'd.attendance_status',
                        'd.status',
                        'd.scheduled_check_in',
                        'd.actual_check_in'
                    )
                    ->get();

                foreach ($rows as $row) {
                    $attStatus  = strtolower(trim((string) ($row->attendance_status ?? '')));
                    $ketStatus  = strtolower(trim((string) ($row->status ?? '')));
                    $actualIn   = trim((string) ($row->actual_check_in ?? ''));
                    $schedIn    = trim((string) ($row->scheduled_check_in ?? ''));

                    $hasActualIn = $actualIn !== '' && $actualIn !== '00:00:00' && $actualIn !== '00:00';
                    $hasSchedIn  = $schedIn !== '' && $schedIn !== '00:00:00' && $schedIn !== '00:00';

                    if ($attStatus === 'sakit' || $ketStatus === 'sakit') {
                        $sick++;
                        continue;
                    }

                    if ($attStatus === 'alfa' || $ketStatus === 'alfa') {
                        $alpha++;
                        continue;
                    }

                    $isPresent = in_array($attStatus, ['berangkat', 'masuk', 'hadir', 'tepat waktu', 'terlambat', 'late'], true)
                        || in_array($ketStatus, ['tepat waktu', 'terlambat', 'late', 'hadir', 'masuk'], true)
                        || $hasActualIn;

                    if ($isPresent) {
                        $present++;
                    }

                    $isLate = str_contains($ketStatus, 'terlambat')
                        || str_contains($ketStatus, 'late')
                        || str_contains($attStatus, 'terlambat')
                        || str_contains($attStatus, 'late');

                    if (! $isLate && $hasActualIn && $hasSchedIn) {
                        try {
                            $sched = Carbon::parse($schedIn);
                            $act   = Carbon::parse($actualIn);
                            if ($act->gt($sched)) {
                                $isLate = true;
                            }
                        } catch (\Throwable $e) {
                            // abaikan jika format waktu tidak dapat diparsing
                        }
                    }

                    if ($isLate) {
                        $late++;
                    }
                }
            }

            // Fallback ke attendance_log_details jika belum ada data di employee_attendance_details
            if ($present === 0 && $late === 0 && $sick === 0 && $alpha === 0 && Schema::hasTable('attendance_log_details')) {
                $logQuery = DB::table('attendance_log_details');
                if ($startDate && $endDate) {
                    $logQuery->whereBetween('date', [$startDate, $endDate]);
                }
                if ($restrictToUserDept) {
                    $deptEmployeeNips = $resolvedDeptId
                        ? Employee::where('department_id', $resolvedDeptId)->pluck('nip')->filter()->unique()->values()
                        : collect();

                    $hasLogDeptId   = Schema::hasColumn('attendance_log_details', 'department_id');
                    $hasLogDeptName = Schema::hasColumn('attendance_log_details', 'department_name');
                    $hasLogNip      = Schema::hasColumn('attendance_log_details', 'nip');

                    $logQuery->where(function ($q) use ($resolvedDeptId, $resolvedDeptName, $deptEmployeeNips, $hasLogDeptId, $hasLogDeptName, $hasLogNip) {
                        $hasCondition = false;
                        if ($resolvedDeptId && $hasLogDeptId) {
                            $q->where('department_id', $resolvedDeptId);
                            $hasCondition = true;
                        }
                        if ($resolvedDeptName !== '' && $hasLogDeptName) {
                            $q->{$hasCondition ? 'orWhere' : 'where'}('department_name', $resolvedDeptName);
                            $hasCondition = true;
                        }
                        if ($hasLogNip && $deptEmployeeNips->isNotEmpty()) {
                            $q->{$hasCondition ? 'orWhereIn' : 'whereIn'}('nip', $deptEmployeeNips);
                            $hasCondition = true;
                        }
                        if (! $hasCondition) {
                            $q->whereRaw('1 = 0');
                        }
                    });
                }
                $present = (int) (clone $logQuery)->where('attendance_type', 'in')->count();
            }
        } catch (\Throwable $e) {
            // Biarkan statistik karyawan tetap tampil walau query kehadiran gagal
        }

        return response()->json([
            'status' => 'success',
            'data'   => [
                'present'            => (int) $present,
                'late'               => (int) $late,
                'sick'               => (int) $sick,
                'alpha'              => (int) $alpha,
                'active_employees'   => (int) ($employeeStats->active_count ?? 0),
                'inactive_employees' => (int) ($employeeStats->inactive_count ?? 0),
            ],
        ]);
    }
}