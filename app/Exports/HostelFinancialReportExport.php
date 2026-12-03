
<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithTitle;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;

class HostelFinancialReportExport implements
    FromArray,
    WithHeadings,
    WithTitle,
    ShouldAutoSize
{
    protected array $report;

    public function __construct(array $report)
    {
        $this->report = $report;
    }

    public function headings(): array
    {
        return [
            'Hostel',
            'Room',
            'Residents',
            'Expected Rent',
            'Collected',
            'Discount',
            'Fine',
            'Pending',
            'Collection %',
        ];
    }

    public function array(): array
    {
        $rows = [];

        foreach ($this->report['hostels'] as $hostel) {

            foreach ($hostel['rooms'] as $room) {

                $percentage = $room['expected'] > 0
                    ? round(
                        ($room['collected'] / $room['expected']) * 100,
                        2
                    )
                    : 0;

                $rows[] = [
                    $hostel['hostel_name'],
                    $room['room_no'],
                    $room['persons'],
                    $room['expected'],
                    $room['collected'],
                    $room['discount'],
                    $room['fine'],
                    $room['pending'],
                    $percentage . '%',
                ];
            }

            // Hostel subtotal
            $rows[] = [
                $hostel['hostel_name'] . ' - TOTAL',
                '',
                $hostel['persons'],
                $hostel['expected'],
                $hostel['collected'],
                $hostel['discount'],
                $hostel['fine'],
                $hostel['pending'],
                $hostel['expected'] > 0
                    ? round(
                        ($hostel['collected'] / $hostel['expected']) * 100,
                        2
                    ) . '%'
                    : '0%',
            ];

            $rows[] = [];
        }

        $total = $this->report['totals'];

        $rows[] = [
            'GRAND TOTAL',
            '',
            $total['persons'],
            $total['expected'],
            $total['collected'],
            $total['discount'],
            $total['fine'],
            $total['pending'],
            $total['expected'] > 0
                ? round(
                    ($total['collected'] / $total['expected']) * 100,
                    2
                ) . '%'
                : '0%',
        ];

        return $rows;
    }

    public function title(): string
    {
        return 'Hostel Financial Report';
    }
}
