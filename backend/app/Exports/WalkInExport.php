<?php

namespace App\Exports;

use App\Http\Controllers\Api\V1\ReportController;
use App\Models\Attendance;
use App\Models\Event;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithTitle;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class WalkInExport implements
    FromCollection,
    WithHeadings,
    WithMapping,
    WithStyles,
    WithTitle,
    ShouldAutoSize
{
    private int $row = 0;

    public function __construct(
        protected Event $event,
        protected string $generatedBy,
        protected ?string $department = null,
        protected ?string $yearLevel = null
    ) {}

    public function title(): string
    {
        return 'Walk-Ins';
    }

    public function collection()
    {
        return Attendance::with('student')
            ->where('event_id', $this->event->id)
            ->where('status', 'walk_in')
            ->when($this->department, fn ($q) => $q->whereHas('student', fn ($sq) => $sq->where('department', $this->department)))
            ->when($this->yearLevel, fn ($q) => $q->whereHas('student', fn ($sq) => $sq->where('year_level', $this->yearLevel)))
            ->orderBy('check_in_time', 'asc')
            ->get();
    }

    public function headings(): array
    {
        return [
            '#',
            'Student ID',
            'Full Name',
            'Course',
            'Department',
            'Year Level',
            'Check-In Time',
            'Check-Out Time',
            'Check-Out Type',
        ];
    }

    public function map($att): array
    {
        $this->row++;

        return [
            $this->row,
            $att->student?->student_id_number ?? '—',
            $att->student?->full_name ?? '—',
            $att->student?->course ?? '—',
            $att->student?->department ?? '—',
            $att->student?->year_level ?? '—',
            $att->check_in_time?->format('Y-m-d H:i:s') ?? '—',
            $att->check_out_time?->format('Y-m-d H:i:s') ?? 'N/A',
            ReportController::resolveCheckoutLabel($att),
        ];
    }

    public function styles(Worksheet $sheet): array
    {
        return [
            1 => [
                'font' => ['bold' => true, 'color' => ['argb' => 'FFFFFFFF']],
                'fill' => [
                    'fillType'   => Fill::FILL_SOLID,
                    'startColor' => ['argb' => 'FF1565C0'],
                ],
            ],
        ];
    }
}
