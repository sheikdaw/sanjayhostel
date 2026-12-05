<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithColumnWidths;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class HostelFinancialReportExport implements FromArray, WithHeadings, WithStyles, WithColumnWidths
{
    protected $report;
    protected $rows = [];

    public function __construct(array $report)
    {
        $this->report = $report;
        $this->buildRows();
    }

    private function buildRows()
    {
        foreach ($this->report['hostels'] as $hostel) {

            // Hostel Header
            $this->rows[] = [
                $hostel['hostel_name'],
                '',
                '',
                'Billed residents: ' . $hostel['persons'] . ' / Vacant: ' . $hostel['vacant_beds'],
                $hostel['expected'],
                $hostel['collected'],
                $hostel['discount'],
                $hostel['fine'],
                $hostel['pending'],
                '',
            ];

            foreach ($hostel['rooms'] as $room) {

                // Room Header
                $this->rows[] = [
                    'Room ' . $room['room_no'],
                    '',
                    '',
                    'Billed residents: ' . $room['persons'] . ' / Vacant: ' . $room['vacant_beds'],
                    $room['expected'],
                    $room['collected'],
                    $room['discount'],
                    $room['fine'],
                    $room['pending'],
                    '',
                ];

                // Bed & Resident Rows
                foreach ($room['beds'] as $bed) {

                    $this->rows[] = [
                        'Bed ' . $bed['bed_no'] . ' (' . $bed['bed_type'] . ')',
                        $bed['employee_code'] ?? '—',
                        $bed['name'] ?? '—',
                        $bed['status'],
                        $bed['expected'],
                        $bed['collected'],
                        $bed['discount'],
                        $bed['fine'],
                        $bed['pending'],
                        $bed['utr_id'],
                    ];
                }
            }

            // Spacing
            $this->rows[] = array_fill(0, 10, '');
        }

        // Grand Total
        $this->rows[] = [
            'GRAND TOTAL',
            '',
            '',
            'Billed residents: ' . $this->report['totals']['persons'] .
            ' / Vacant: ' . $this->report['totals']['vacant_beds'],
            $this->report['totals']['expected'],
            $this->report['totals']['collected'],
            $this->report['totals']['discount'],
            $this->report['totals']['fine'],
            $this->report['totals']['pending'],
            '',
        ];
    }

    public function array(): array
    {
        return $this->rows;
    }

    public function headings(): array
    {
        return [
            'Hostel / Room / Bed',
            'Employee Code',
            'Employee Name',
            'Status',
            'Expected (₹)',
            'Collected (₹)',
            'Discount (₹)',
            'Fine (₹)',
            'Pending (₹)',
            'UTR / Transaction ID',
        ];
    }

    public function styles(Worksheet $sheet)
    {
        // Column headings
        $sheet->getStyle('1:1')->getFont()->setBold(true);

        // Grand Total
        $highestRow = $sheet->getHighestRow();
        $sheet->getStyle("A{$highestRow}:J{$highestRow}")
            ->getFont()->setBold(true);

        return [];
    }

    public function columnWidths(): array
    {
        return [
            'A' => 30,
            'B' => 20,
            'C' => 25,
            'D' => 15,
            'E' => 15,
            'F' => 15,
            'G' => 15,
            'H' => 15,
            'I' => 15,
            'J' => 35,
        ];
    }
}
