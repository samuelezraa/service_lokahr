<?php

namespace App\Http\Controllers;

use App\Exports\EmployeePresenceReportExport;
use App\Models\Department;
use App\Models\Employee;
use App\Models\EmployeeAttendanceDetail;
use App\Models\Period;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Maatwebsite\Excel\Excel as ExcelWriter;
use Maatwebsite\Excel\Facades\Excel;

class EmployeePresenceReportController extends Controller
{
    /**
     * GET /api/reports/employee-presence
     */
    public function index(Request $request)
    {
        $search    = $request->input('search');
        $startDate = $request->input('start_date');
        $endDate   = $request->input('end_date');
        $periode   = $request->input('periode');
        $perPage   = (int) $request->input('per_page', 25);

        $effectiveStart = !empty($startDate) ? Carbon::parse($startDate)->format('Y-m-d') : null;
        $effectiveEnd   = !empty($endDate) ? Carbon::parse($endDate)->format('Y-m-d') : null;

        if (!empty($periode) && (!$effectiveStart || !$effectiveEnd)) {
            $periodObj = Period::where('code', $periode)
                ->orWhere('id', $periode)
                ->first();

            if ($periodObj) {
                $effectiveStart = $effectiveStart ?? Carbon::parse($periodObj->start_date)->format('Y-m-d');
                $effectiveEnd   = $effectiveEnd   ?? Carbon::parse($periodObj->end_date)->format('Y-m-d');
            }
        }

        // Ambil detail kehadiran dari EmployeeAttendanceDetail yang berstatus masuk / punya jam absen aktual
        $detailQuery = EmployeeAttendanceDetail::with(['employeeAttendance'])
            ->where(function ($q) {
                $q->whereIn('attendance_status', ['Berangkat', 'Masuk', 'Hadir'])
                  ->orWhere(function ($q2) {
                      $q2->whereNotNull('actual_check_in')
                         ->where('actual_check_in', '!=', '00:00:00');
                  })
                  ->orWhere(function ($q3) {
                      $q3->whereNotNull('actual_check_out')
                         ->where('actual_check_out', '!=', '00:00:00');
                  });
            });

        if ($effectiveStart && $effectiveEnd) {
            $detailQuery->whereBetween('date', [$effectiveStart, $effectiveEnd]);
        } elseif ($effectiveStart) {
            $detailQuery->whereDate('date', '>=', $effectiveStart);
        } elseif ($effectiveEnd) {
            $detailQuery->whereDate('date', '<=', $effectiveEnd);
        } elseif (!empty($periode)) {
            $detailQuery->whereHas('employeeAttendance', function ($q) use ($periode) {
                $q->where('period_code', $periode);
            });
        }

        $allDetails = $detailQuery->get();

        // Petakan karyawan aktif untuk mencocokkan departemen & menyaring karyawan nonaktif
        $activeEmployees = Employee::with('department')
            ->where('is_active', true)
            ->get();

        $empByNip  = $activeEmployees->keyBy(fn ($e) => strtolower(trim((string) $e->nip)));
        $empByCode = $activeEmployees->keyBy(fn ($e) => strtolower(trim((string) $e->employee_id)));

        $deptQuery = Department::query();
        if (!empty($search)) {
            $deptQuery->where('name', 'like', "%{$search}%");
        }
        $departments = $deptQuery->orderBy('name')->get();

        // Hitung Total Pax per departemen (1 karyawan x 1 hari masuk = 1 pax)
        $allDeptRows = $departments->map(function ($dept) use ($allDetails, $empByNip, $empByCode) {
            $deptNameLower = strtolower(trim((string) $dept->name));

            $totalPax = $allDetails->map(function ($item) use ($dept, $deptNameLower, $empByNip, $empByCode) {
                $att = $item->employeeAttendance;
                if (!$att) {
                    return null;
                }

                $nipKey  = strtolower(trim((string) ($att->nip ?? '')));
                $codeKey = strtolower(trim((string) ($att->employee_id ?? '')));

                $emp = ($nipKey !== '' ? $empByNip->get($nipKey) : null)
                    ?? ($codeKey !== '' ? $empByCode->get($codeKey) : null);

                if (!$emp) {
                    return null;
                }

                $empDeptId   = (int) ($emp->department_id ?? 0);
                $attDeptName = strtolower(trim((string) ($att->department_name ?? '')));

                $belongsToDept = ($empDeptId === (int) $dept->id)
                    || ($attDeptName !== '' && $attDeptName === $deptNameLower);

                if (!$belongsToDept) {
                    return null;
                }

                $dateStr = $item->date ? Carbon::parse($item->date)->format('Y-m-d') : '';
                if ($dateStr === '') {
                    return null;
                }

                return $dateStr . '|emp:' . $emp->id;
            })->filter()->unique()->count();

            return [
                'id'         => (string) $dept->id,
                'department' => $dept->name,
                'totalPax'   => (int) $totalPax,
            ];
        })->filter(fn ($row) => $row['totalPax'] > 0)->values();

        $grandTotalPax = (int) $allDeptRows->sum('totalPax');

        $total       = $allDeptRows->count();
        $lastPage    = max(1, (int) ceil($total / max(1, $perPage)));
        $currentPage = min(max(1, (int) $request->input('page', 1)), $lastPage);
        $offset      = ($currentPage - 1) * $perPage;
        $pagedItems  = $allDeptRows->slice($offset, $perPage)->values();

        return response()->json([
            'success'       => true,
            'data'          => $pagedItems,
            'grandTotalPax' => $grandTotalPax,
            'meta'          => [
                'current_page' => $currentPage,
                'from'         => $total > 0 ? $offset + 1 : null,
                'last_page'    => $lastPage,
                'per_page'     => $perPage,
                'to'           => $total > 0 ? min($offset + $perPage, $total) : null,
                'total'        => $total,
            ],
        ]);
    }

    /**
     * GET /api/reports/employee-presence/export
     */
    public function export(Request $request)
    {
        $search    = $request->query('search');
        $periode   = $request->query('periode');
        $startDate = $request->query('start_date');
        $endDate   = $request->query('end_date');

        $fileName = 'laporan-kehadiran-karyawan-' . date('Y-m-d') . '.xlsx';

        return Excel::download(
            new EmployeePresenceReportExport($search, $periode, $startDate, $endDate),
            $fileName,
            ExcelWriter::XLSX
        );
    }
}