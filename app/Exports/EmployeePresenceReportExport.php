<?php

namespace App\Exports;

use App\Models\Department;
use App\Models\Employee;
use App\Models\EmployeeAttendanceDetail;
use App\Models\Period;
use Carbon\Carbon;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithStyles;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class EmployeePresenceReportExport implements FromArray, WithHeadings, ShouldAutoSize, WithStyles
{
    protected ?string $search;
    protected ?string $periode;
    protected ?string $startDate;
    protected ?string $endDate;

    public function __construct(
        ?string $search = null,
        ?string $periode = null,
        ?string $startDate = null,
        ?string $endDate = null
    ) {
        $this->search    = $search;
        $this->periode   = $periode;
        $this->startDate = $startDate;
        $this->endDate   = $endDate;
    }

    public function styles(Worksheet $sheet): array
    {
        $lastRow = $sheet->getHighestRow();
        return [
            1        => ['font' => ['bold' => true]],
            $lastRow => ['font' => ['bold' => true]],
        ];
    }

    public function array(): array
    {
        $effectiveStart = !empty($this->startDate) ? Carbon::parse($this->startDate)->format('Y-m-d') : null;
        $effectiveEnd   = !empty($this->endDate) ? Carbon::parse($this->endDate)->format('Y-m-d') : null;

        if (!empty($this->periode) && (!$effectiveStart || !$effectiveEnd)) {
            $periodObj = Period::where('code', $this->periode)
                ->orWhere('id', $this->periode)
                ->first();

            if ($periodObj) {
                $effectiveStart = $effectiveStart ?? Carbon::parse($periodObj->start_date)->format('Y-m-d');
                $effectiveEnd   = $effectiveEnd   ?? Carbon::parse($periodObj->end_date)->format('Y-m-d');
            }
        }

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
        } elseif (!empty($this->periode)) {
            $periode = $this->periode;
            $detailQuery->whereHas('employeeAttendance', function ($q) use ($periode) {
                $q->where('period_code', $periode);
            });
        }

        $allDetails = $detailQuery->get();

        $activeEmployees = Employee::with('department')
            ->where('is_active', true)
            ->get();

        $empByNip  = $activeEmployees->keyBy(fn ($e) => strtolower(trim((string) $e->nip)));
        $empByCode = $activeEmployees->keyBy(fn ($e) => strtolower(trim((string) $e->employee_id)));

        $deptQuery = Department::query();
        if (!empty($this->search)) {
            $deptQuery->where('name', 'like', "%{$this->search}%");
        }
        $departments = $deptQuery->orderBy('name')->get();

        $data = [];
        $index = 1;
        $grandTotalPax = 0;

        foreach ($departments as $dept) {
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

            if ($totalPax <= 0) {
                continue;
            }

            $grandTotalPax += $totalPax;

            $data[] = [
                $index++,
                $dept->name ?? '-',
                (int) $totalPax,
            ];
        }

        $data[] = [
            '',
            'TOTAL SELURUHNYA',
            (int) $grandTotalPax,
        ];

        return $data;
    }

    public function headings(): array
    {
        return [
            'No',
            'Departemen',
            'Total Pax Kehadiran',
        ];
    }
}