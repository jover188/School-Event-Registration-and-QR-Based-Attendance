<?php

namespace App\Exports;

use App\Http\Controllers\Api\V1\ReportController;
use App\Models\Attendance;
use App\Models\Student;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithTitle;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class StudentHistoryExport implements
    FromCollection,
    WithHeadings,
    WithMapping,
    WithStyles,
    WithTitle,
    ShouldAutoSize
{
    private int $row = 0;

    public function __construct(
        protected Student $student,
        protected string $generatedBy,
        protected ?string $dateFrom = null,
        protected ?string $dateTo = null,
        protected ?string $status = null
    ) {}

    public function title(): string
    {
        return 'Student History';
    }

    public function collection()
    {
        return Attendance::with('event')
            ->where('student_id', $this->student->id)
            ->when($this->status, fn ($q) => $q->where('status', $this->status))
            ->when($this->dateFrom, fn ($q) => $q->whereHas('event', fn ($eq) => $eq->where('event_date', '>=', $this->dateFrom)))
            ->when($this->dateTo, fn ($q) => $q->whereHas('event', fn ($eq) => $eq->where('event_date', '<=', $this->dateTo)))
            ->orderBy('check_in_time', 'desc')
            ->get();
    }

    public function headings(): array
    {
        return [
            '#',
            'Event Title',
            'Event Date',
            'Venue',
            'Status',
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
            $att->event?->title ?? '—',
            $att->event?->event_date?->format('Y-m-d') ?? '—',
            $att->event?->venue ?? '—',
            strtoupper($att->status),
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
                    'startColor' => ['argb' => 'FF1A237E'],
                ],
            ],
        ];
    }
}
