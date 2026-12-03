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
            foreach ($hostel['rooms'] as $room) {
                foreach ($room['residents'] as $resident) {
                    $this->rows[] = [
                        $hostel['hostel_name'],
                        $room['room_no'],
                        $resident['code'],
                        $resident['name'],
                        $resident['expected'],
                        $resident['discount'],
                        $resident['fine'],
                        $resident['collected'],
                        $resident['pending'],
                        $resident['utr_id'], // 🔑 Added UTR ID
                    ];
                }
            }

            // 🔑 Add a summary row for Vacant Beds per hostel
            if (!empty($hostel['vacant_beds'])) {
                $this->rows[] = [
                    $hostel['hostel_name'] . ' - VACANT BEDS',
                    '',
                    '',
                    $hostel['vacant_beds'],
                    '',
                    '',
                    '',
                    '',
                    '',
                    '',
                ];
            }

            // Empty row for spacing between hostels
            $this->rows[] = ['', '', '', '', '', '', '', '', '', ''];
        }

        // Append Grand Totals
        $this->rows[] = [
            'GRAND TOTAL',
            '',
            '',
            'Total Residents: ' . $this->report['totals']['persons'],
            $this->report['totals']['expected'],
            $this->report['totals']['discount'],
            $this->report['totals']['fine'],
            $this->report['totals']['collected'],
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
            'Hostel Name',
            'Room No',
            'Resident Code',
            'Resident Name',
            'Expected (₹)',
            'Discount (₹)',
            'Fine (₹)',
            'Collected (₹)',
            'Pending (₹)',
            'UTR / Transaction ID', // 🔑 Added UTR ID
        ];
    }

    public function styles(Worksheet $sheet)
    {
        // Bold the heading row
        $sheet->getStyle('1:1')->getFont()->setBold(true);

        // Bold the Grand Total row
        $highestRow = $sheet->getHighestRow();
        $sheet->getStyle("A{$highestRow}:J{$highestRow}")->getFont()->setBold(true);

        return [];
    }

    public function columnWidths(): array
    {
        return [
            'A' => 30, // Hostel Name
            'B' => 12, // Room No
            'C' => 18, // Resident Code
            'D' => 30, // Resident Name
            'E' => 15, // Expected
            'F' => 15, // Discount
            'G' => 15, // Fine
            'H' => 15, // Collected
            'I' => 15, // Pending
            'J' => 35, // UTR ID
        ];
    }
}
