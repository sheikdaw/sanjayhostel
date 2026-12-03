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
            // 🔹 Hostel Header Row
            $this->rows[] = [
                $hostel['hostel_name'],
                '',
                'Active: ' . $hostel['persons'] . ' / Vacant: ' . $hostel['vacant_beds'],
                $hostel['expected'],
                $hostel['collected'],
                $hostel['discount'],
                $hostel['fine'],
                $hostel['pending'],
                '',
            ];

            foreach ($hostel['rooms'] as $room) {
                // 🔹 Room Header Row
                $this->rows[] = [
                    '   Room ' . $room['room_no'],
                    '',
                    'Active: ' . $room['persons'] . ' / Vacant: ' . $room['vacant_beds'],
                    $room['expected'],
                    $room['collected'],
                    $room['discount'],
                    $room['fine'],
                    $room['pending'],
                    '',
                ];

                // 🔹 Bed & Resident Rows
                foreach ($room['beds'] as $bed) {
                    $this->rows[] = [
                        '      Bed ' . $bed['bed_no'] . ' (' . $bed['bed_type'] . ')',
                        $bed['code'], // Resident Code or "—"
                        $bed['status'], // OCCUPIED or VACANT
                        $bed['expected'],
                        $bed['collected'],
                        $bed['discount'],
                        $bed['fine'],
                        $bed['pending'],
                        $bed['utr_id'], // UTR / Txn ID
                    ];
                }
            }

            // Empty row for spacing between hostels
            $this->rows[] = ['', '', '', '', '', '', '', '', ''];
        }

        // 🔹 Grand Totals
        $this->rows[] = [
            'GRAND TOTAL',
            '',
            'Active: ' . $this->report['totals']['persons'] . ' / Vacant: ' . $this->report['totals']['vacant_beds'],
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
            'Resident Code',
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
        // Bold the heading row
        $sheet->getStyle('1:1')->getFont()->setBold(true);

        // Bold the Grand Total row
        $highestRow = $sheet->getHighestRow();
        $sheet->getStyle("A{$highestRow}:I{$highestRow}")->getFont()->setBold(true);

        return [];
    }

    public function columnWidths(): array
    {
        return [
            'A' => 35, // Hostel / Room / Bed
            'B' => 18, // Resident Code
            'C' => 15, // Status
            'D' => 15, // Expected
            'E' => 15, // Collected
            'F' => 15, // Discount
            'G' => 15, // Fine
            'H' => 15, // Pending
            'I' => 35, // UTR ID
        ];
    }
}
