<?php

namespace App\Http\Controllers;

use App\Models\CustomWorkHour;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class CustomWorkHourController extends Controller
{
    public function index(Request $request)
    {
        $query = CustomWorkHour::query();

        // 1. Search Global (Code, Work Scheme, Description)
        if ($request->has('search') && !empty($request->search)) {
            $search = $request->search;
            $query->where(function($q) use ($search) {
                $q->where('code', 'like', "%{$search}%")
                  ->orWhere('work_scheme', 'like', "%{$search}%")
                  ->orWhere('description', 'like', "%{$search}%");
            });
        }

        // 2. Filter Status (Aktif / Non Aktif)
        if ($request->has('status') && $request->status !== null && $request->status !== '') {
            $status = filter_var($request->status, FILTER_VALIDATE_BOOLEAN);
            $query->where('is_active', $status);
        }

        $perPage = $request->input('per_page', 25);
        $customWorkHours = $query->latest()->paginate($perPage);

        return response()->json([
            'success' => true,
            'data'    => $customWorkHours->items(),
            'meta'    => [
                'current_page' => $customWorkHours->currentPage(),
                'from'         => $customWorkHours->firstItem(),
                'last_page'    => $customWorkHours->lastPage(),
                'per_page'     => $customWorkHours->perPage(),
                'to'           => $customWorkHours->lastItem(),
                'total'        => $customWorkHours->total(),
            ]
        ]);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'start_date'  => 'required|date',
            'end_date'    => 'required|date|after_or_equal:start_date',
            'work_scheme' => 'required|string|max:50',
            'clock_in'    => 'required|date_format:H:i:s',
            'tolerance'   => 'nullable|date_format:H:i:s',
            'description' => 'nullable|string',
            'is_active'   => 'boolean',
        ]);

        if ($this->hasOverlappingSchemeSchedule(
            (string) $validated['start_date'],
            (string) $validated['end_date'],
            (string) $validated['work_scheme']
        )) {
            throw ValidationException::withMessages([
                'start_date' => ['Tanggal pada rentang ini sudah digunakan untuk skema hari kerja yang sama. Gunakan tanggal berbeda atau skema yang berbeda.'],
            ]);
        }

        $latestRecord = CustomWorkHour::latest('id')->first();
        $nextNumber = $latestRecord ? $latestRecord->id + 1 : 1;
        $validated['code'] = 'CUS' . str_pad($nextNumber, 3, '0', STR_PAD_LEFT);
        $validated['is_active'] = $validated['is_active'] ?? true;

        $customWorkHour = CustomWorkHour::create($validated);

        if ($customWorkHour->is_active) {
            app(InputScheduleController::class)->applyCustomWorkHoursForDateRange(
                (string) $customWorkHour->start_date,
                (string) $customWorkHour->end_date,
                (string) $customWorkHour->work_scheme
            );
        }

        return response()->json([
            'success' => true,
            'message' => 'Custom work hour created successfully',
            'data'    => $customWorkHour
        ], 201);
    }

    public function show($id)
    {
        $customWorkHour = CustomWorkHour::findOrFail($id);

        return response()->json([
            'success' => true,
            'data'    => $customWorkHour
        ]);
    }

    public function update(Request $request, $id)
    {
        $customWorkHour = CustomWorkHour::findOrFail($id);

        $oldStart = (string) $customWorkHour->start_date;
        $oldEnd   = (string) $customWorkHour->end_date;

        $validated = $request->validate([
            'start_date'  => 'sometimes|required|date',
            'end_date'    => 'sometimes|required|date|after_or_equal:start_date',
            'work_scheme' => 'sometimes|required|string|max:50',
            'clock_in'    => 'sometimes|required|date_format:H:i:s',
            'tolerance'   => 'nullable|date_format:H:i:s',
            'description' => 'nullable|string',
            'is_active'   => 'boolean',
        ]);

        $targetStart   = (string) ($validated['start_date'] ?? $customWorkHour->start_date);
        $targetEnd     = (string) ($validated['end_date'] ?? $customWorkHour->end_date);
        $targetScheme  = (string) ($validated['work_scheme'] ?? $customWorkHour->work_scheme);

        if ($this->hasOverlappingSchemeSchedule(
            $targetStart,
            $targetEnd,
            $targetScheme,
            (int) $customWorkHour->id
        )) {
            throw ValidationException::withMessages([
                'start_date' => ['Tanggal pada rentang ini sudah digunakan untuk skema hari kerja yang sama. Gunakan tanggal berbeda atau skema yang berbeda.'],
            ]);
        }

        $customWorkHour->update($validated);

        // Jika di-nonaktifkan atau rentang tanggal/skema diubah, sinkronkan ulang periode yang beririsan
        $syncStart = min($oldStart, (string) $customWorkHour->start_date);
        $syncEnd   = max($oldEnd, (string) $customWorkHour->end_date);

        $matchingPeriodCodes = \App\Models\Period::where(function ($sub) {
                $sub->where('is_closed', false)->orWhereNull('is_closed');
            })
            ->whereDate('start_date', '<=', $syncEnd)
            ->whereDate('end_date', '>=', $syncStart)
            ->pluck('code');

        $inputScheduleController = app(InputScheduleController::class);
        foreach ($matchingPeriodCodes as $pCode) {
            $inputScheduleController->syncEmployeesForPeriod((string) $pCode, true);
        }

        return response()->json([
            'success' => true,
            'message' => 'Custom work hour updated successfully',
            'data'    => $customWorkHour
        ]);
    }

    public function destroy($id)
    {
        $customWorkHour = CustomWorkHour::findOrFail($id);
        $startDate = (string) $customWorkHour->start_date;
        $endDate   = (string) $customWorkHour->end_date;

        $customWorkHour->delete();

        $matchingPeriodCodes = \App\Models\Period::where(function ($sub) {
                $sub->where('is_closed', false)->orWhereNull('is_closed');
            })
            ->whereDate('start_date', '<=', $endDate)
            ->whereDate('end_date', '>=', $startDate)
            ->pluck('code');

        $inputScheduleController = app(InputScheduleController::class);
        foreach ($matchingPeriodCodes as $pCode) {
            $inputScheduleController->syncEmployeesForPeriod((string) $pCode, true);
        }

        return response()->json([
            'success' => true,
            'message' => 'Custom work hour deleted successfully'
        ]);
    }

    private function normalizeScheme(string $scheme): string
    {
        $cleaned = preg_replace('/^skema\s*/i', '', trim($scheme));
        return strtolower(preg_replace('/\s+/', ' ', (string) $cleaned));
    }

    private function hasOverlappingSchemeSchedule(
        string $startDate,
        string $endDate,
        string $workScheme,
        ?int $ignoreId = null
    ): bool {
        $normalizedTarget = $this->normalizeScheme($workScheme);

        $candidates = CustomWorkHour::query()
            ->when($ignoreId !== null, fn ($q) => $q->where('id', '!=', $ignoreId))
            ->whereDate('start_date', '<=', $endDate)
            ->whereDate('end_date', '>=', $startDate)
            ->get();

        foreach ($candidates as $item) {
            if ($this->normalizeScheme((string) $item->work_scheme) === $normalizedTarget) {
                return true;
            }
        }

        return false;
    }
}