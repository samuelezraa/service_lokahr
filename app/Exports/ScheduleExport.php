<?php

namespace App\Exports;

use App\Models\Schedule;
use Carbon\Carbon;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;

class ScheduleExport implements FromArray, WithHeadings, ShouldAutoSize, WithEvents
{
    protected array $selectedIds;
    protected array $filters;

    public function __construct(array $selectedIds = [], array $filters = [])
    {
        $this->selectedIds = array_values(array_filter($selectedIds));
        $this->filters = $filters;
    }

    private function formatTime($time): string
    {
        if ($time === null || $time === '') {
            return '00:00:00';
        }

        $val = trim((string) $time);
        if ($val === '' || $val === '-') {
            return '00:00:00';
        }

        try {
            if (is_numeric($val)) {
                return Carbon::instance(\PhpOffice\PhpSpreadsheet\Shared\Date::excelToDateTimeObject((float) $val))->format('H:i:s');
            }

            return Carbon::parse($val)->format('H:i:s');
        } catch (\Exception $e) {
            return '00:00:00';
        }
    }

    public function array(): array
    {
        $query = Schedule::with([
            'employee.department',
            'employee.subDepartment',
            'employee.workScheduleScheme',
            'department',
            'subDepartment',
            'scheduleDetails',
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

        if (!empty($this->selectedIds)) {
            $query->whereIn('id', $this->selectedIds);
        }

        if (!empty($this->filters['search'])) {
            $search = trim((string) $this->filters['search']);
            $query->where(function ($q) use ($search) {
                $q->where('nip', 'like', "%{$search}%")
                  ->orWhere('employee_name', 'like', "%{$search}%")
                  ->orWhereHas('employee', function ($empQ) use ($search) {
                      $empQ->where('employee_id', 'like', "%{$search}%")
                           ->orWhere('nip', 'like', "%{$search}%")
                           ->orWhere('full_name', 'like', "%{$search}%");
                  });
            });
        }

        if (!empty($this->filters['department_id'])) {
            $query->where('department_id', $this->filters['department_id']);
        }

        if (!empty($this->filters['sub_department_id'])) {
            $query->where('sub_department_id', $this->filters['sub_department_id']);
        }

        $schedules = $query->orderByDesc('id')
            ->get()
            ->groupBy(function ($schedule) {
                return (string) ($schedule->employee_id ?? $schedule->employee?->employee_id ?? $schedule->nip ?? $schedule->id);
            })
            ->map(function ($group) {
                // Prioritaskan baris schedule yang sudah punya scheduleDetails; jika tidak ada, ambil id terbaru
                return $group->first(fn ($item) => $item->scheduleDetails && $item->scheduleDetails->count() > 0)
                    ?? $group->first();
            })
            ->values();

        $data = [];
        $days = ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'];

        foreach ($schedules as $schedule) {
            $details = $schedule->scheduleDetails->keyBy(function ($item) {
                return strtolower(trim((string) $item->day_of_week));
            });

            $row = [
                $schedule->employee?->employee_id ?? $schedule->employee?->nip ?? $schedule->nip ?? '-',
                $schedule->employee?->full_name ?? $schedule->employee_name ?? '-',
                $schedule->employee?->department?->name ?? $schedule->department_name ?? $schedule->department?->name ?? '-',
                $schedule->employee?->subDepartment?->name ?? $schedule->sub_department_name ?? $schedule->subDepartment?->name ?? '-',
            ];

            foreach ($days as $day) {
                $dayDetail = $details->get($day);

                $isInactive = $dayDetail && ($dayDetail->is_active === false || (int) $dayDetail->is_active === 0);

                $rawIn = $isInactive
                    ? '00:00:00'
                    : ($dayDetail?->check_in_time
                        ?? $dayDetail?->start_time
                        ?? $dayDetail?->jam_masuk
                        ?? '00:00:00');

                $rawOut = $isInactive
                    ? '00:00:00'
                    : ($dayDetail?->check_out_time
                        ?? $dayDetail?->end_time
                        ?? $dayDetail?->jam_keluar
                        ?? '00:00:00');

                $row[] = $this->formatTime($rawIn);
                $row[] = $this->formatTime($rawOut);
            }

            $data[] = $row;
        }

        return $data;
    }

    public function headings(): array
    {
        return [
            'ID Karyawan',
            'Nama Karyawan',
            'Departemen',
            'Sub Departemen',
            'Senin Masuk', 'Senin Keluar',
            'Selasa Masuk', 'Selasa Keluar',
            'Rabu Masuk', 'Rabu Keluar',
            'Kamis Masuk', 'Kamis Keluar',
            'Jumat Masuk', 'Jumat Keluar',
            'Sabtu Masuk', 'Sabtu Keluar',
            'Minggu Masuk', 'Minggu Keluar',
        ];
    }

    public function registerEvents(): array
    {
        return [
            AfterSheet::class => function (AfterSheet $event) {
                $sheet = $event->sheet->getDelegate();
                $sheet->getStyle('A1:R1')->applyFromArray([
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
