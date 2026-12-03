<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Hostel;
use App\Models\ResidentStay;
use App\Models\Payment;
use Barryvdh\DomPDF\Facade\Pdf;
use Maatwebsite\Excel\Facades\Excel;
use App\Exports\HostelFinancialReportExport;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;

class HostelFinancialReportController extends Controller
{
    /**
     * Main report page
     */
    public function index(Request $request)
    {
        $user = auth()->user();

        abort_unless($user, 403);

        $isAdmin = method_exists($user, 'isAdmin')
            ? $user->isAdmin()
            : false;

        $allowedIds = $isAdmin
            ? null
            : (is_array($user->hostel_ids ?? null)
                ? $user->hostel_ids
                : (array) ($user->hostel_ids ?? []));

        $hostelsQuery = Hostel::query()
            ->orderBy('hostel_name');

        if (!$isAdmin) {
            $hostelsQuery->whereIn('id', $allowedIds ?: [0]);
        }

        $hostels = $hostelsQuery->get();

        $validated = $request->validate([
            'month' => 'nullable|date_format:Y-m',
            'hostel_id' => 'nullable|integer',
        ]);

        $month = $validated['month'] ?? now()->format('Y-m');

        $hostelId = $validated['hostel_id'] ?? 'all';

        if ($hostelId !== 'all' && $hostelId !== null) {
            abort_unless(
                $hostels->contains('id', (int) $hostelId),
                403,
                'You do not have access to this hostel.'
            );
        }

        $report = $this->generateReport(
            $month,
            $hostelId,
            $allowedIds
        );

        return view('admin.reports.hostel-financial', [
            'hostels' => $hostels,
            'report' => $report,
            'selectedMonth' => $month,
            'selectedHostel' => $hostelId,
        ]);
    }

    /**
     * Generate hostel and room wise report
     */
    private function generateReport(
        string $month,
        $hostelId = 'all',
        ?array $allowedIds = null
    ): array {

        $date = Carbon::createFromFormat('Y-m', $month);

        $startDate = $date->copy()->startOfMonth();
        $endDate = $date->copy()->endOfMonth();

        /*
        |--------------------------------------------------------------------------
        | 1. Get residents who are strictly ACTIVE and have no vacate date
        |--------------------------------------------------------------------------
        */
        $staysQuery = ResidentStay::with([
            'resident.hostel',
            'resident.room'
        ])
        ->whereDate('join_date', '<=', $endDate)
        // 🔑 FIX: We only want residents who are STILL active (no vacate date)
        ->whereNull('vacate_date')
        ->whereHas('resident', function ($q) use (
            $hostelId,
            $allowedIds
        ) {
            // 🔑 FIX: Enforce active status at the resident level as well
            $q->where('status', 'ACTIVE');

            if ($hostelId !== 'all') {
                $q->where('hostel_id', $hostelId);
            }

            if ($allowedIds !== null) {
                $q->whereIn('hostel_id', $allowedIds ?: [0]);
            }
        })
        ->orderBy('join_date');

        $stays = $staysQuery->get();

        /*
        |--------------------------------------------------------------------------
        | 2. One resident should count only once in a month.
        |--------------------------------------------------------------------------
        */
        $residentStays = $stays
            ->filter(fn ($stay) => $stay->resident !== null)
            ->groupBy('resident_id')
            ->map(function ($items) {
                return $items->sortByDesc('join_date')->first();
            });

        $residentIds = $residentStays->keys()->all();

        /*
        |--------------------------------------------------------------------------
        | 3. Load selected month's payment records
        |--------------------------------------------------------------------------
        */
        $paymentsQuery = Payment::query()
            ->where('month', $date->month)
            ->where('year', $date->year);

        if ($residentIds) {
            $paymentsQuery->whereIn('resident_id', $residentIds);
        } else {
            $paymentsQuery->whereRaw('1 = 0');
        }

        $payments = $paymentsQuery
            ->get()
            ->groupBy('resident_id');

        /*
        |--------------------------------------------------------------------------
        | 4. Hostel / Room grouping
        |--------------------------------------------------------------------------
        */
        $hostelGroups = [];

        foreach ($residentStays as $residentId => $stay) {

            $resident = $stay->resident;

            if (!$resident || !$resident->hostel) {
                continue;
            }

            $hostel = $resident->hostel;
            $room = $resident->room;

            $hostelKey = $hostel->id;
            $roomKey = $room->id ?? 0;

            if (!isset($hostelGroups[$hostelKey])) {
                $hostelGroups[$hostelKey] = [
                    'hostel_id' => $hostel->id,
                    'hostel_name' => $hostel->hostel_name,
                    'hostel_code' => $hostel->hostel_code,
                    'persons' => 0,
                    'expected' => 0,
                    'collected' => 0,
                    'discount' => 0,
                    'fine' => 0,
                    'pending' => 0,
                    'rooms' => [],
                ];
            }

            if (!isset($hostelGroups[$hostelKey]['rooms'][$roomKey])) {
                $hostelGroups[$hostelKey]['rooms'][$roomKey] = [
                    'room_id' => $room?->id,
                    'room_no' => $room?->room_no ?? 'Unassigned',
                    'persons' => 0,
                    'expected' => 0,
                    'collected' => 0,
                    'discount' => 0,
                    'fine' => 0,
                    'pending' => 0,
                    'residents' => [],
                ];
            }

            /*
            |--------------------------------------------------------------------------
            | Expected rent
            |--------------------------------------------------------------------------
            */
            $expected = (float) (
                $stay->rent_amount ?? $resident->rent_amount
            );

            /*
            |--------------------------------------------------------------------------
            | Actual payments
            |--------------------------------------------------------------------------
            */
            $residentPayments = $payments->get(
                $residentId,
                collect()
            );

            $collected = (float) $residentPayments->sum(
                fn ($p) =>
                    (float) $p->cash_paid_amount +
                    (float) $p->upi_paid_amount
            );

            $discount = (float) $residentPayments->sum('discount_amount');
            $fine = (float) $residentPayments->sum('fine_amount');

            /*
            |--------------------------------------------------------------------------
            | Pending calculation
            |--------------------------------------------------------------------------
            */
            $pending = max(
                0,
                round($expected + $fine - $discount - $collected, 2)
            );

            $expected = round($expected, 2);
            $collected = round($collected, 2);
            $discount = round($discount, 2);
            $fine = round($fine, 2);

            $hostelGroups[$hostelKey]['persons']++;
            $hostelGroups[$hostelKey]['expected'] += $expected;
            $hostelGroups[$hostelKey]['collected'] += $collected;
            $hostelGroups[$hostelKey]['discount'] += $discount;
            $hostelGroups[$hostelKey]['fine'] += $fine;
            $hostelGroups[$hostelKey]['pending'] += $pending;

            $hostelGroups[$hostelKey]['rooms'][$roomKey]['persons']++;
            $hostelGroups[$hostelKey]['rooms'][$roomKey]['expected'] += $expected;
            $hostelGroups[$hostelKey]['rooms'][$roomKey]['collected'] += $collected;
            $hostelGroups[$hostelKey]['rooms'][$roomKey]['discount'] += $discount;
            $hostelGroups[$hostelKey]['rooms'][$roomKey]['fine'] += $fine;
            $hostelGroups[$hostelKey]['rooms'][$roomKey]['pending'] += $pending;

            $hostelGroups[$hostelKey]['rooms'][$roomKey]['residents'][] = [
                'name' => $resident->name,
                'code' => $resident->resident_code,
                'expected' => $expected,
                'collected' => $collected,
                'discount' => $discount,
                'fine' => $fine,
                'pending' => $pending,
            ];
        }

        /*
        |--------------------------------------------------------------------------
        | 5. Sort hostel and room
        |--------------------------------------------------------------------------
        */
        ksort($hostelGroups);

        foreach ($hostelGroups as &$hostelGroup) {

            ksort($hostelGroup['rooms']);

            foreach ($hostelGroup['rooms'] as &$roomGroup) {

                foreach ([
                    'expected',
                    'collected',
                    'discount',
                    'fine',
                    'pending'
                ] as $field) {
                    $roomGroup[$field] = round($roomGroup[$field], 2);
                }

                usort(
                    $roomGroup['residents'],
                    fn ($a, $b) => strcmp($a['name'], $b['name'])
                );
            }

            unset($roomGroup);

            foreach ([
                'expected',
                'collected',
                'discount',
                'fine',
                'pending'
            ] as $field) {
                $hostelGroup[$field] = round(
                    $hostelGroup[$field],
                    2
                );
            }
        }

        unset($hostelGroup);

        /*
        |--------------------------------------------------------------------------
        | 6. Overall totals
        |--------------------------------------------------------------------------
        */
        $totals = [
            'persons' => 0,
            'expected' => 0,
            'collected' => 0,
            'discount' => 0,
            'fine' => 0,
            'pending' => 0,
        ];

        foreach ($hostelGroups as $group) {
            foreach ($totals as $key => $value) {
                $totals[$key] += $group[$key];
            }
        }

        foreach ([
            'expected',
            'collected',
            'discount',
            'fine',
            'pending'
        ] as $key) {
            $totals[$key] = round($totals[$key], 2);
        }

        return [
            'month' => $date->format('F Y'),
            'month_value' => $month,
            'hostels' => array_values($hostelGroups),
            'totals' => $totals,
        ];
    }

    /**
     * PDF Download
     */
    public function pdf(Request $request)
    {
        $validated = $request->validate([
            'month' => 'required|date_format:Y-m',
            'hostel_id' => 'nullable|integer',
        ]);

        $user = auth()->user();

        $isAdmin = method_exists($user, 'isAdmin')
            ? $user->isAdmin()
            : false;

        $allowedIds = $isAdmin
            ? null
            : (is_array($user->hostel_ids ?? null)
                ? $user->hostel_ids
                : (array) ($user->hostel_ids ?? []));

        $hostelId = $request->input('hostel_id', 'all');

        if ($hostelId !== 'all') {
            abort_unless(
                Hostel::whereIn(
                    'id',
                    $allowedIds ?? Hostel::pluck('id')->all()
                )->whereKey($hostelId)->exists(),
                403
            );
        }

        $report = $this->generateReport(
            $validated['month'],
            $hostelId,
            $allowedIds
        );

        $pdf = Pdf::loadView(
            'admin.reports.hostel-financial-pdf',
            compact('report')
        )->setPaper('a4', 'landscape');

        return $pdf->download(
            'hostel-financial-' . $validated['month'] . '.pdf'
        );
    }

    /**
     * Excel Download
     */
    public function excel(Request $request)
    {
        $validated = $request->validate([
            'month' => 'required|date_format:Y-m',
            'hostel_id' => 'nullable|integer',
        ]);

        $user = auth()->user();

        $isAdmin = method_exists($user, 'isAdmin')
            ? $user->isAdmin()
            : false;

        $allowedIds = $isAdmin
            ? null
            : (is_array($user->hostel_ids ?? null)
                ? $user->hostel_ids
                : (array) ($user->hostel_ids ?? []));

        $hostelId = $request->input('hostel_id', 'all');

        if ($hostelId !== 'all') {
            abort_unless(
                Hostel::whereIn(
                    'id',
                    $allowedIds ?? Hostel::pluck('id')->all()
                )->whereKey($hostelId)->exists(),
                403
            );
        }

        $report = $this->generateReport(
            $validated['month'],
            $hostelId,
            $allowedIds
        );

        return Excel::download(
            new HostelFinancialReportExport($report),
            'hostel-financial-' . $validated['month'] . '.xlsx'
        );
    }
}
