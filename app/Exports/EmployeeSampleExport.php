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

class EmployeeSampleExport implements FromArray, WithHeadings, ShouldAutoSize, WithEvents
{
    private function formatNip(?string $nip): string
    {
        $digits = preg_replace('/\D/', '', (string) $nip);
        $digits = substr($digits, 0, 10);

        if (strlen($digits) <= 2) {
            return $digits;
        }
        if (strlen($digits) <= 6) {
            return substr($digits, 0, 2) . '-' . substr($digits, 2);
        }

        return substr($digits, 0, 2) . '-' . substr($digits, 2, 4) . '-' . substr($digits, 6);
    }

    public function array(): array
    {
        $emp = Employee::with([
            'department',
            'subDepartment',
            'position',
            'grade',
            'workScheduleScheme',
        ])->where('is_active', true)->first()
            ?? Employee::with([
                'department',
                'subDepartment',
                'position',
                'grade',
                'workScheduleScheme',
            ])->first();

        if ($emp) {
            $empId = substr(preg_replace('/\D/', '', (string) $emp->employee_id), 0, 6) ?: '1001';
            $nip   = $this->formatNip($emp->nip) ?: '22-0001-01';

            return [
                [
                    $empId,
                    $nip,
                    $emp->full_name ?? 'Budi Santoso',
                    $emp->email ?? 'budi@lokahr.com',
                    $emp->phone ?? '081234567890',
                    $emp->department?->name ?? 'IT',
                    $emp->subDepartment?->name ?? 'Frontend Engineering',
                    $emp->position?->title ?? $emp->position?->name ?? 'Staff',
                    $emp->grade?->name ?? 'Staff / Junior',
                    $emp->workScheduleScheme?->name ?? 'Skema 5-2',
                    $emp->join_date ? Carbon::parse($emp->join_date)->format('d-m-Y') : '15-01-2024',
                    $emp->birth_date ? Carbon::parse($emp->birth_date)->format('d-m-Y') : '20-05-1995',
                    $emp->is_active ? 'Aktif' : 'Non Aktif',
                ]
            ];
        }

        // Fallback hanya jika tabel employees benar-benar masih kosong
        return [
            [
                '1001',
                '22-0001-01',
                'Contoh Karyawan',
                'contoh@lokahr.com',
                '081234567890',
                'IT',
                'Frontend Engineering',
                'Programmer Officer',
                'Staff / Junior',
                'Skema 5-2',
                '15-01-2024',
                '20-05-1995',
                'Aktif',
            ]
        ];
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
            'Status',
        ];
    }

    public function registerEvents(): array
    {
        return [
            AfterSheet::class => function (AfterSheet $event) {
                $sheet = $event->sheet->getDelegate();
                $sheet->getStyle('A1:M1')->applyFromArray([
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