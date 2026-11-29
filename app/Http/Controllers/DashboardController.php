<?php

namespace App\Http\Controllers;

use App\Models\Department;
use App\Models\Employee;
use App\Models\Period;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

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

        $user = $request->user();
        $deptId = $user?->department_id;
        $rawDept = $user?->getRawOriginal('department');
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

        // 1. Statistik Karyawan Aktif & Non Aktif (hanya pakai kolom department_id di tabel employees)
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

        // 2. Statistik Kehadiran dari attendance_log_details
        $query = DB::table('attendance_log_details');

        if ($startDate && $endDate) {
            $query->whereBetween('date', [$startDate, $endDate]);
        }

        if ($restrictToUserDept) {
            $deptEmployeeNips = $resolvedDeptId
                ? Employee::where('department_id', $resolvedDeptId)
                    ->pluck('nip')
                    ->filter()
                    ->unique()
                    ->values()
                : collect();

            $query->where(function ($q) use ($resolvedDeptId, $resolvedDeptName, $deptEmployeeNips) {
                $hasCondition = false;
                if ($resolvedDeptId) {
                    $q->where('department_id', $resolvedDeptId);
                    $hasCondition = true;
                }
                if ($resolvedDeptName !== '') {
                    $q->{$hasCondition ? 'orWhere' : 'where'}('department_name', $resolvedDeptName);
                    $hasCondition = true;
                }
                if ($deptEmployeeNips->isNotEmpty()) {
                    $q->{$hasCondition ? 'orWhereIn' : 'whereIn'}('nip', $deptEmployeeNips);
                }
                if (! $hasCondition && $deptEmployeeNips->isEmpty()) {
                    $q->whereRaw('1 = 0');
                }
            });
        }

        $present = (clone $query)->where('attendance_type', 'in')->count();
        $late    = 0;
        $sick    = 0;
        $alpha   = 0;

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