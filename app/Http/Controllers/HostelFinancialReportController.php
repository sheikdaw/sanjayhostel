<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Barryvdh\DomPDF\Facade\Pdf;
use App\Exports\HostelFinancialReportExport;
use Maatwebsite\Excel\Facades\Excel;

class HostelFinancialReportController extends Controller
{
    /**
     * Show the on-screen report.
     */
    public function index(Request $request)
    {
        $report = $this->buildReport($request);

        $hostels = \App\Models\Hostel::orderBy('hostel_name')->get();

        return view('admin.reports.hostel-financial', [
            'report'         => $report,
            'hostels'        => $hostels,
            'selectedMonth'  => $request->get('month', now()->format('Y-m')),
            'selectedHostel' => $request->get('hostel_id', 'all'),
        ]);
    }

    /**
     * Download PDF.
     */
    public function pdf(Request $request)
    {
        $request->validate([
            'month'     => 'required|date_format:Y-m',
            'hostel_id' => 'nullable',
        ]);

        $report = $this->buildReport($request);

        $pdf = Pdf::loadView('admin.reports.hostel-financial-pdf', [
            'report' => $report,
        ])->setPaper('a4', 'landscape');

        $filename = 'hostel-financial-report-' . $report['month'] . '.pdf';

        // FORCE DOWNLOAD (not stream)
        return $pdf->download($filename);
    }

    /**
     * Download Excel.
     */
    public function excel(Request $request)
    {
        $request->validate([
            'month'     => 'required|date_format:Y-m',
            'hostel_id' => 'nullable',
        ]);

        $report = $this->buildReport($request);

        $filename = 'hostel-financial-report-' . $report['month'] . '.xlsx';

        return Excel::download(new HostelFinancialReportExport($report), $filename);
    }

    /**
     * Shared report builder (used by index, pdf, excel).
     */
    private function buildReport(Request $request): array
    {
        $month      = $request->get('month', now()->format('Y-m'));
        $hostelId   = $request->get('hostel_id', 'all');

        // ---- Fetch hostels ----
        $hostelQuery = \App\Models\Hostel::with([
            'rooms.residents',
            'rooms.residents.payments' => function ($q) use ($month) {
                $q->where('month', $month);
            },
        ])->orderBy('hostel_name');

        if ($hostelId !== 'all') {
            $hostelQuery->where('id', $hostelId);
        }

        $hostels = $hostelQuery->get();

        $totals = [
            'persons'   => 0,
            'expected'  => 0,
            'discount'  => 0,
            'fine'      => 0,
            'collected' => 0,
            'pending'   => 0,
        ];

        $hostelData = [];

        foreach ($hostels as $hostel) {
            $hostelRow = [
                'hostel_name'  => $hostel->hostel_name,
                'hostel_code'  => $hostel->hostel_code ?? '',
                'persons'      => 0,
                'expected'     => 0,
                'discount'     => 0,
                'fine'         => 0,
                'collected'    => 0,
                'pending'      => 0,
                'vacant_beds'  => 0,
                'rooms'        => [],
            ];

            foreach ($hostel->rooms as $room) {
                $roomRow = [
                    'room_no'   => $room->room_no,
                    'persons'   => 0,
                    'expected'  => 0,
                    'discount'  => 0,
                    'fine'      => 0,
                    'collected' => 0,
                    'pending'   => 0,
                    'residents' => [],
                ];

                // Vacant beds
                $occupied = $room->residents->where('status', 'active')->count();
                $vacant   = max(0, ($room->total_beds ?? 0) - $occupied);
                $hostelRow['vacant_beds'] += $vacant;

                foreach ($room->residents as $resident) {
                    if ($resident->status !== 'active') {
                        continue;
                    }

                    $expected  = (float) $resident->monthly_rent;
                    $discount  = 0.0;
                    $fine      = 0.0;
                    $collected = 0.0;
                    $utrId     = '';

                    foreach ($resident->payments as $p) {
                        $collected += (float) $p->amount;
                        if (!empty($p->utr_id)) {
                            $utrId = $p->utr_id;
                        }
                    }

                    $pending = $expected - $discount - $collected + $fine;
                    if ($pending < 0) $pending = 0;

                    $residentRow = [
                        'code'      => $resident->employee_code ?? $resident->code ?? '',
                        'name'      => $resident->name,
                        'expected'  => $expected,
                        'discount'  => $discount,
                        'fine'      => $fine,
                        'collected' => $collected,
                        'pending'   => $pending,
                        'utr_id'    => $utrId,
                    ];

                    $roomRow['residents'][] = $residentRow;
                    $roomRow['persons']++;
                    $roomRow['expected']  += $expected;
                    $roomRow['discount']  += $discount;
                    $roomRow['fine']      += $fine;
                    $roomRow['collected'] += $collected;
                    $roomRow['pending']   += $pending;
                }

                $hostelRow['rooms'][]    = $roomRow;
                $hostelRow['persons']   += $roomRow['persons'];
                $hostelRow['expected']  += $roomRow['expected'];
                $hostelRow['discount']  += $roomRow['discount'];
                $hostelRow['fine']      += $roomRow['fine'];
                $hostelRow['collected'] += $roomRow['collected'];
                $hostelRow['pending']   += $roomRow['pending'];
            }

            $hostelData[] = $hostelRow;

            $totals['persons']   += $hostelRow['persons'];
            $totals['expected']  += $hostelRow['expected'];
            $totals['discount']  += $hostelRow['discount'];
            $totals['fine']      += $hostelRow['fine'];
            $totals['collected'] += $hostelRow['collected'];
            $totals['pending']   += $hostelRow['pending'];
        }

        return [
            'month'   => $month,
            'hostels' => $hostelData,
            'totals'  => $totals,
        ];
    }
}
