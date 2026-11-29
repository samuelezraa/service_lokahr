<?php

namespace App\Exports;

use App\Models\Employee;
use Carbon\Carbon;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;

class EmployeeExport implements FromArray, WithHeadings, ShouldAutoSize, WithEvents
{
    protected array $selectedIds;
    protected array $filters;

    public function __construct(array $selectedIds = [], array $filters = [])
    {
        $this->selectedIds = array_filter($selectedIds);
        $this->filters = $filters;
    }

    public function array(): array
    {
        $query = Employee::with([
            'department',
            'subDepartment',
            'position',
            'grade',
            'workScheduleScheme',
        ]);

        // 1. Jika ada baris yang dicentang (checkbox), export berdasarkan ID terpilih
        if (!empty($this->selectedIds)) {
            $query->whereIn('id', $this->selectedIds);
        } else {
            // 2. Jika tidak ada yang dicentang, export berdasarkan filter aktif di tabel
            if (!empty($this->filters['search'])) {
                $search = $this->filters['search'];
                $query->where(function ($q) use ($search) {
                    $q->where('full_name', 'like', "%{$search}%")
                      ->orWhere('nip', 'like', "%{$search}%")
                      ->orWhere('employee_id', 'like', "%{$search}%")
                      ->orWhere('email', 'like', "%{$search}%")
                      ->orWhere('phone', 'like', "%{$search}%");
                });
            }
            if (!empty($this->filters['department_id'])) {
                $query->where('department_id', $this->filters['department_id']);
            }
            if (!empty($this->filters['sub_department_id'])) {
                $query->where('sub_department_id', $this->filters['sub_department_id']);
            }
            if (!empty($this->filters['position_id'])) {
                $query->where('position_id', $this->filters['position_id']);
            }
            if (!empty($this->filters['grade_id'])) {
                $query->where('grade_id', $this->filters['grade_id']);
            }
            if (isset($this->filters['status']) && $this->filters['status'] !== '') {
                $status = filter_var($this->filters['status'], FILTER_VALIDATE_BOOLEAN);
                $query->where('is_active', $status);
            }
        }

        $employees = $query->latest()->get();
        $data = [];

        foreach ($employees as $emp) {
            $data[] = [
                $emp->employee_id,
                $emp->nip,
                $emp->full_name,
                $emp->email ?? '-',
                $emp->phone,
                $emp->department?->name ?? '-',
                $emp->subDepartment?->name ?? '-',
                $emp->position?->title ?? $emp->position?->name ?? '-',
                $emp->grade?->name ?? '-',
                $emp->workScheduleScheme?->name ?? '-',
                $emp->join_date ? Carbon::parse($emp->join_date)->format('d-m-Y') : '-',
                $emp->birth_date ? Carbon::parse($emp->birth_date)->format('d-m-Y') : '-',
                $emp->age_years !== null ? (int) floor($emp->age_years) : 0,
                $emp->work_duration_months !== null ? (int) floor($emp->work_duration_months) : 0,
                $emp->is_active ? 'Aktif' : 'Non Aktif',
            ];
        }

        return $data;
    }

    public function headings(): array
    {
        return [
            'ID Karyawan',
            'NIP',
            'Nama',
            'Email',
            'No. Telepon',
            'Departemen',
            'Sub Departemen',
            'POS',
            'Grade',
            'Skema Hari Kerja',
            'Tanggal Bergabung',
            'Tanggal Lahir',
            'Umur (Thn)',
            'Lama Kerja (Bln)',
            'Status',
        ];
    }

    public function registerEvents(): array
    {
        return [
            AfterSheet::class => function (AfterSheet $event) {
                $sheet = $event->sheet->getDelegate();
                $sheet->getStyle('A1:O1')->applyFromArray([
                    'font' => ['bold' => true],
                    'alignment' => [
                        'horizontal' => Alignment::HORIZONTAL_CENTER,
                        'vertical'   => Alignment::VERTICAL_CENTER,
                    ],
                    'fill' => [
                        'fillType'   => Fill::FILL_SOLID,
                        'startColor' => ['rgb' => 'F3F4F6'],
                    ],
                    'borders' => [
                        'allBorders' => [
                            'borderStyle' => Border::BORDER_THIN,
                            'color'       => ['rgb' => 'D1D5DB'],
                        ],
                    ],
                ]);
            },
        ];
    }
}