<?php

namespace App\Http\Controllers;

use App\Models\Payment;
use App\Models\Resident;
use App\Models\Hostel;
use App\Models\Room;
use App\Http\Controllers\EsslController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\Log;
use Carbon\Carbon;
use Illuminate\Support\Str;
use App\Models\ResidentStay;


class PaymentController extends Controller
{
    private const DATE_DISCOUNT_1_5  = 250.0;
    private const DATE_DISCOUNT_6_10 = 125.0;

    /* =========================================================
     |  PAGE
     ========================================================= */

    public function index()
    {
        $user = auth()->user();

        $hostelQuery = Hostel::orderBy('hostel_name');
        if (!$user->isAdmin()) {
            $hostelQuery->whereIn('id', $user->hostel_ids ?? []);
        }
        $hostels = $hostelQuery->get(['id', 'hostel_name', 'hostel_code']);

        return view('admin.payments.index', compact('hostels'));
    }

    /* =========================================================
     |  DATE DISCOUNT (based on a given date)
     ========================================================= */

    private function getDateBasedDiscount(?Carbon $asOf = null, ?Carbon $rentMonth = null): float
    {
        $date = ($asOf ?? Carbon::now())->copy();

        // Current month and year check
        if (!$date->isSameMonth($rentMonth ?? Carbon::now())) {
            return 0.0;
        }

        $day = (int) $date->day;

        if ($day >= 1 && $day <= 5) {
            return self::DATE_DISCOUNT_1_5;
        }

        if ($day >= 6 && $day <= 10) {
            return self::DATE_DISCOUNT_6_10;
        }

        return 0.0;
    }

    /**
     * Date discount for a HISTORICAL month.
     * Uses day-01 of that month → since payment was expected early.
     * If a payment row exists for that month, we trust the DB value instead.
     */
    private function getHistoricalMonthDiscount(int $month, int $year): float
    {
        return 0.0; // No automatic discount on unpaid historical rent.
    }

    /* =========================================================
     |  BUILD ROWS
     ========================================================= */



    private function buildRows(Request $request): array
    {
        $user = auth()->user();

        $month        = (int) ($request->input('month') ?: now()->month);
        $year         = (int) ($request->input('year') ?: now()->year);
        $hostelId     = $request->input('hostel_id');
        $roomNo       = $request->input('room_no');
        $bedNo        = $request->input('bed_no');
        $filterStatus = strtoupper($request->input('status') ?? '');
        $search       = $request->input('search');

        $selectedMonthStart = Carbon::create($year, $month, 1)->startOfMonth();
        $selectedMonthEnd   = $selectedMonthStart->copy()->endOfMonth();
        $selectedKey        = $selectedMonthStart->format('Y-m');

        // Residents
        $residentQuery = Resident::with(['hostel', 'room', 'bed'])
            ->orderBy('name');

        if (!$user->isAdmin()) {
            $residentQuery->whereIn('hostel_id', $user->hostel_ids ?? []);
        }

        if ($hostelId) {
            $residentQuery->where('hostel_id', $hostelId);
        }

        if ($roomNo) {
            $residentQuery->whereHas('room', function ($q) use ($roomNo) {
                $q->where('room_no', 'LIKE', "%{$roomNo}%");
            });
        }

        if ($bedNo) {
            $residentQuery->whereHas('bed', function ($q) use ($bedNo) {
                $q->where('bed_no', 'LIKE', "%{$bedNo}%");
            });
        }

        if ($search) {
            $residentQuery->where(function ($q) use ($search) {
                $q->where('name', 'LIKE', "%{$search}%")
                    ->orWhere('resident_code', 'LIKE', "%{$search}%")
                    ->orWhere('phone', 'LIKE', "%{$search}%");
            });
        }

        $residents = $residentQuery->get();

        $residentIds = $residents->pluck('id')->toArray();

        // Load all existing payment records.
        $allPayments = Payment::whereIn('resident_id', $residentIds)->get();

        $paymentsByResident = [];

        foreach ($allPayments as $payment) {
            $key = $payment->year . '-' . str_pad($payment->month, 2, '0', STR_PAD_LEFT);

            $paymentsByResident[$payment->resident_id][$key][] = $payment;
        }

        // Load Stay History.
        $allStays = ResidentStay::whereIn('resident_id', $residentIds)
            ->orderBy('join_date')
            ->orderBy('id')
            ->get()
            ->groupBy('resident_id');

        /*
     * Return the stay that overlaps the requested month.
     * If multiple stays overlap the same month, use the latest stay's rent.
     */
        $getStayForMonth = function ($residentId, Carbon $monthDate) use ($allStays) {

            $monthStart = $monthDate->copy()->startOfMonth();
            $monthEnd   = $monthDate->copy()->endOfMonth();

            $stays = $allStays->get($residentId, collect());

            return $stays
                ->filter(function ($stay) use ($monthStart, $monthEnd) {

                    $joinDate = Carbon::parse($stay->join_date);

                    $vacateDate = $stay->vacate_date
                        ? Carbon::parse($stay->vacate_date)
                        : null;

                    return $joinDate->lte($monthEnd)
                        && (!$vacateDate || $vacateDate->gte($monthStart));
                })
                ->sortByDesc(fn($stay) => $stay->join_date->format('Y-m-d') . sprintf('%020d', $stay->id))
                ->first();
        };

        $rows = [];

        $stats = [
            'total' => 0,
            'paid' => 0,
            'partial' => 0,
            'pending' => 0,
            'unpaid' => 0,
            'total_rent' => 0,
            'total_paid' => 0,
            'total_balance' => 0,
            'paid_amount' => 0,
            'partial_amount' => 0,
            'unpaid_amount' => 0,
            'pending_amount' => 0,
            'total_date_discount' => 0,
        ];

        $todayDiscount = $selectedMonthStart->isSameMonth(now())
            ? $this->getDateBasedDiscount(now(), $selectedMonthStart)
            : 0.0;

        foreach ($residents as $resident) {

            $previousPending = 0;
            $previousPendingMonths = [];

            $firstStay = $allStays->get($resident->id, collect())->first();
            $firstPaymentMonth = collect(array_keys($paymentsByResident[$resident->id] ?? []))->sort()->first();
            $startDates = array_filter([
                $firstStay?->join_date?->format('Y-m-d'),
                $firstPaymentMonth ? $firstPaymentMonth . '-01' : null,
            ]);
            if (!$startDates) {
                continue;
            }
            $joinMonth = Carbon::parse(min($startDates))->startOfMonth();

            /*
        |--------------------------------------------------------------------------
        | Previous Month Pending
        |--------------------------------------------------------------------------
        */

            $cursor = $joinMonth->copy();

            while ($cursor->lt($selectedMonthStart)) {

                $key = $cursor->format('Y-m');

                $payments = $paymentsByResident[$resident->id][$key] ?? [];

                $stay = $getStayForMonth($resident->id, $cursor);

                if (count($payments) > 0) {

                    /*
                 * Existing payment:
                 * Always trust its saved balance.
                 * Do not recalculate or overwrite old payment information.
                 *
                 * This also preserves previously recorded pending amounts.
                 */
                    $dueThisMonth = 0;

                    foreach ($payments as $payment) {
                        $dueThisMonth += (float) $payment->balance_amount;
                    }
                } elseif ($stay) {

                    /*
                 * No payment record:
                 * Generate rent only if Stay History confirms occupancy.
                 */
                    $monthRent = (float) (
                        $stay->rent_amount ?? $resident->rent_amount
                    );

                    $monthDiscount = $this->getHistoricalMonthDiscount(
                        (int) $cursor->month,
                        (int) $cursor->year
                    );

                    $dueThisMonth = max(0, $monthRent - $monthDiscount);
                } else {

                    // No stay and no payment record: no rent for this month.
                    $dueThisMonth = 0;
                }

                if ($dueThisMonth > 0) {

                    $previousPending += $dueThisMonth;

                    $previousPendingMonths[] = [
                        'month' => (int) $cursor->month,
                        'year' => (int) $cursor->year,
                        'label' => $cursor->format('M Y'),
                        'amount' => round($dueThisMonth, 2),
                    ];
                }

                $cursor->addMonth();
            }

            /*
        |--------------------------------------------------------------------------
        | Selected Month Payments
        |--------------------------------------------------------------------------
        */

            $currentPayments = $paymentsByResident[$resident->id][$selectedKey] ?? [];

            $currentStay = $getStayForMonth(
                $resident->id,
                $selectedMonthStart
            );

            $hasCurrentPayments = count($currentPayments) > 0;

            $currentPaid = 0;
            $storedDiscount = 0;
            $currentFine = 0;
            $savedRent = 0;
            $savedBalance = 0;

            $paymentId = null;
            $receiptNo = 'N/A';
            $paymentDate = null;
            $paymentType = null;
            $remark = null;

            foreach ($currentPayments as $payment) {

                $currentPaid +=
                    (float) $payment->cash_paid_amount +
                    (float) $payment->upi_paid_amount;

                $storedDiscount += (float) $payment->discount_amount;
                $currentFine += (float) $payment->fine_amount;

                $savedRent += (float) $payment->rent_amount;
                $savedBalance += (float) $payment->balance_amount;

                $paymentId = $payment->id;
                $receiptNo = $payment->receipt_no;
                $paymentDate = $payment->payment_date;
                $paymentType = $payment->payment_type;
                $remark = $payment->remark;
            }

            /*
        |--------------------------------------------------------------------------
        | Current Month Rent
        |--------------------------------------------------------------------------
        */

            if ($hasCurrentPayments) {

                // Existing payment: use its saved rent and balance.
                $currentRent = $savedRent;
                $totalDiscount = $storedDiscount;

                $currentDue = max(
                    0,
                    $savedRent + $currentFine - $storedDiscount
                );

                // Important: do not recalculate a saved payment balance.
                $currentBalance = max(0, $savedBalance);
            } elseif ($currentStay) {

                // No payment yet: calculate rent from Stay History.
                $currentRent = (float) (
                    $currentStay->rent_amount ?? $resident->rent_amount
                );

                $totalDiscount = $todayDiscount;

                $currentDue = max(
                    0,
                    $currentRent - $totalDiscount
                );

                $currentBalance = $currentDue;
            } else {

                // No stay and no payment: no current rent.
                $currentRent = 0;
                $totalDiscount = 0;
                $currentDue = 0;
                $currentBalance = 0;
            }

            /*
        |--------------------------------------------------------------------------
        | Discount Split For Display
        |--------------------------------------------------------------------------
        */

            $manualDiscount = 0;
            $dateDiscount = 0;

            if ($hasCurrentPayments) {

                $savedDateDisc = $paymentDate
                    ? $this->getDateBasedDiscount(Carbon::parse($paymentDate), $selectedMonthStart)
                    : 0;

                if ($savedDateDisc > 0 && $storedDiscount >= $savedDateDisc) {

                    $dateDiscount = $savedDateDisc;
                    $manualDiscount = $storedDiscount - $savedDateDisc;
                } elseif ($savedDateDisc > 0 && $storedDiscount < $savedDateDisc) {

                    $dateDiscount = $storedDiscount;
                } else {

                    $manualDiscount = $storedDiscount;
                }
            } elseif ($currentStay) {

                $dateDiscount = $todayDiscount;
            }

            /*
        |--------------------------------------------------------------------------
        | Status
        |--------------------------------------------------------------------------
        */

            $hasPreviousPending = $previousPending > 0;

            $hasCurrentUnpaid = $currentStay && !$hasCurrentPayments;

            $hasCurrentPartial = $hasCurrentPayments && $currentBalance > 0;

            $hasCurrentPaid = $hasCurrentPayments && $currentBalance <= 0;

            if ($hasPreviousPending) {
                $status = 'PENDING';
            } elseif ($hasCurrentUnpaid) {
                $status = 'UNPAID';
            } elseif ($hasCurrentPartial) {
                $status = 'PARTIAL';
            } elseif ($hasCurrentPaid) {
                $status = 'PAID';
            } else {
                // No current stay/payment and no previous pending.
                continue;
            }

            /*
        |--------------------------------------------------------------------------
        | Filter By Status
        |--------------------------------------------------------------------------
        */

            if ($filterStatus && $filterStatus !== 'ALL') {

                $match = false;

                if ($filterStatus === 'PENDING' && $hasPreviousPending) {
                    $match = true;
                }

                if ($filterStatus === 'UNPAID' && $hasCurrentUnpaid) {
                    $match = true;
                }

                if ($filterStatus === 'PARTIAL' && $hasCurrentPartial) {
                    $match = true;
                }

                if ($filterStatus === 'PAID' && $hasCurrentPaid) {
                    $match = true;
                }

                if (!$match) {
                    continue;
                }
            }

            /*
        |--------------------------------------------------------------------------
        | Build Row
        |--------------------------------------------------------------------------
        */

            $rows[] = [
                'resident_id' => $resident->id,
                'resident_code' => $resident->resident_code,
                'resident_name' => $resident->name,
                'phone' => $resident->phone,
                'profile_image' => $resident->profile_image,

                'hostel_name' => $resident->hostel->hostel_name ?? 'N/A',
                'hostel_id' => $resident->hostel_id,
                'room_no' => $resident->room->room_no ?? 'N/A',
                'bed_no' => $resident->bed->bed_no ?? 'N/A',

                'joining_date' => $resident->joining_date?->format('d M Y') ?? 'N/A',

                'month' => $month,
                'year' => $year,
                'month_label' => $selectedMonthStart->format('F Y'),

                'payment_id' => $paymentId,
                'receipt_no' => $receiptNo,
                'payment_date' => $paymentDate
                    ? Carbon::parse($paymentDate)->format('d M Y')
                    : null,

                'payment_type' => $paymentType,
                'remark' => $remark,

                'rent_amount' => round($currentRent, 2),
                'manual_discount' => round($manualDiscount, 2),
                'date_discount' => round($dateDiscount, 2),
                'total_discount' => round($totalDiscount, 2),
                'discount_amount' => round($totalDiscount, 2),

                'fine_amount' => round($currentFine, 2),
                'current_paid' => round($currentPaid, 2),
                'current_due' => round($currentDue, 2),
                'current_balance' => round($currentBalance, 2),

                'previous_pending' => round($previousPending, 2),
                'previous_pending_months' => $previousPendingMonths,

                'total_due' => round(
                    $previousPending + $currentBalance,
                    2
                ),

                'status' => $status,

                'has_previous_pending' => $hasPreviousPending,
                'has_current_unpaid' => (bool) $hasCurrentUnpaid,
                'has_current_partial' => (bool) $hasCurrentPartial,
                'has_current_paid' => (bool) $hasCurrentPaid,
            ];

            /*
        |--------------------------------------------------------------------------
        | Statistics
        |--------------------------------------------------------------------------
        */

            $stats['total']++;

            $stats['total_rent'] += $currentRent;
            $stats['total_paid'] += $currentPaid;
            $stats['total_balance'] += $previousPending + $currentBalance;
            $stats['total_date_discount'] += $dateDiscount;

            if ($hasCurrentPaid) {
                $stats['paid']++;
                $stats['paid_amount'] += $currentPaid;
            }

            if ($hasCurrentPartial) {
                $stats['partial']++;
                $stats['partial_amount'] += $currentBalance;
            }

            if ($hasCurrentUnpaid) {
                $stats['unpaid']++;
                $stats['unpaid_amount'] += $currentDue;
            }

            if ($hasPreviousPending) {
                $stats['pending']++;
                $stats['pending_amount'] += $previousPending;
            }
        }

        /*
    |--------------------------------------------------------------------------
    | Sort Rows
    |--------------------------------------------------------------------------
    */

        $order = [
            'PENDING' => 1,
            'UNPAID' => 2,
            'PARTIAL' => 3,
            'PAID' => 4,
        ];

        usort($rows, function ($a, $b) use ($order) {

            $oa = $order[$a['status']] ?? 99;
            $ob = $order[$b['status']] ?? 99;

            if ($oa === $ob) {
                return strcmp($a['resident_name'], $b['resident_name']);
            }

            return $oa <=> $ob;
        });

        return [
            'rows' => $rows,
            'stats' => $stats,
            'month' => $month,
            'year' => $year,
            'month_label' => $selectedMonthStart->format('F Y'),
            'hostel_id' => $hostelId,
            'status' => $filterStatus,
            'search' => $search,
            'room_no' => $roomNo,
            'bed_no' => $bedNo,
        ];
    }


    /* =========================================================
     |  FILTER / EXPORT
     ========================================================= */

    public function filter(Request $request)
    {
        $result = $this->buildRows($request);

        return response()->json([
            'success'     => true,
            'rows'        => $result['rows'],
            'stats'       => $result['stats'],
            'month'       => $result['month'],
            'year'        => $result['year'],
            'month_label' => $result['month_label'],
        ]);
    }

    private function buildFilterLabel(array $result): string
    {
        $parts   = [];
        $parts[] = $result['month_label'];

        if ($result['hostel_id']) {
            $hostel  = Hostel::find($result['hostel_id']);
            $parts[] = $hostel ? $hostel->hostel_name : 'Hostel';
        } else {
            $parts[] = 'All Hostels';
        }

        if ($result['status']) {
            $parts[] = ucfirst(strtolower($result['status']));
        } else {
            $parts[] = 'All Statuses';
        }

        if ($result['room_no']) $parts[] = 'Room: ' . $result['room_no'];
        if ($result['bed_no'])  $parts[] = 'Bed: '  . $result['bed_no'];
        if ($result['search'])  $parts[] = 'Search: ' . $result['search'];

        return implode(' | ', $parts);
    }

    public function exportCsv(Request $request)
    {
        $result      = $this->buildRows($request);
        $rows        = $result['rows'];
        $stats       = $result['stats'];
        $filterLabel = $this->buildFilterLabel($result);

        $filename = sprintf('payments-%04d-%02d-%s.csv', $result['year'], $result['month'], $result['hostel_id'] ? 'hostel-' . (int) $result['hostel_id'] : 'all-hostels');

        $headers = [
            'Content-Type'        => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="' . $filename . '"',
        ];

        $callback = function () use ($rows, $stats, $filterLabel) {
            $out = fopen('php://output', 'w');
            fprintf($out, chr(0xEF) . chr(0xBB) . chr(0xBF));

            fputcsv($out, ['PAYMENT REPORT']);
            fputcsv($out, ['Filter: ' . $filterLabel]);
            fputcsv($out, ['Generated: ' . now()->format('d M Y H:i A')]);
            fputcsv($out, []);

            fputcsv($out, ['SUMMARY']);
            fputcsv($out, ['Fully Paid',            $stats['paid'],    '₹' . number_format($stats['paid_amount'], 2)]);
            fputcsv($out, ['Partial',               $stats['partial'], '₹' . number_format($stats['partial_amount'], 2)]);
            fputcsv($out, ['Unpaid',                $stats['unpaid'],  '₹' . number_format($stats['unpaid_amount'], 2)]);
            fputcsv($out, ['Pending (Previous)',    $stats['pending'], '₹' . number_format($stats['pending_amount'], 2)]);
            fputcsv($out, ['Date Discount (Total)', '',                '₹' . number_format($stats['total_date_discount'], 2)]);
            fputcsv($out, ['Total Residents',       $stats['total'],   'Balance: ₹' . number_format($stats['total_balance'], 2)]);
            fputcsv($out, []);

            fputcsv($out, [
                'S.No',
                'Resident Code',
                'Resident Name',
                'Phone',
                'Hostel',
                'Room',
                'Bed',
                'Month',
                'Year',
                'Rent',
                'Manual Discount',
                'Date Discount',
                'Total Discount',
                'Fine',
                'Paid',
                'Current Balance',
                'Previous Pending',
                'Total Due',
                'Status',
                'Payment Date',
                'Receipt No',
                'Remark',
            ]);

            $sno = 1;
            foreach ($rows as $r) {
                fputcsv($out, [
                    $sno++,
                    $r['resident_code'],
                    $r['resident_name'],
                    $r['phone'],
                    $r['hostel_name'],
                    $r['room_no'],
                    $r['bed_no'],
                    $r['month_label'],
                    $r['year'],
                    $r['rent_amount'],
                    $r['manual_discount'],
                    $r['date_discount'],
                    $r['total_discount'],
                    $r['fine_amount'],
                    $r['current_paid'],
                    $r['current_balance'],
                    $r['previous_pending'],
                    $r['total_due'],
                    $r['status'],
                    $r['payment_date'] ?? '—',
                    $r['receipt_no'],
                    $r['remark'] ?? '—',
                ]);
            }

            fclose($out);
        };

        return response()->stream($callback, 200, $headers);
    }

    public function exportPdf(Request $request)
    {
        $result      = $this->buildRows($request);
        $rows        = $result['rows'];
        $stats       = $result['stats'];
        $filterLabel = $this->buildFilterLabel($result);

        return view('admin.payments.export-pdf', [
            'rows'        => $rows,
            'stats'       => $stats,
            'filterLabel' => $filterLabel,
            'generatedAt' => now()->format('d M Y H:i A'),
        ]);
    }

    /* =========================================================
     |  DROPDOWN HELPERS
     ========================================================= */

    public function roomsByHostel($hostelId)
    {
        if (!auth()->user()->hasAccessToHostel($hostelId)) {
            return response()->json(['success' => false, 'message' => 'No access'], 403);
        }

        $rooms = Room::where('hostel_id', $hostelId)
            ->orderBy('room_no')
            ->get(['id', 'room_no']);

        return response()->json(['success' => true, 'rooms' => $rooms]);
    }

    public function residentsByRoom($roomId)
    {
        $room = Room::findOrFail($roomId);
        if (!auth()->user()->hasAccessToHostel($room->hostel_id)) {
            return response()->json(['success' => false, 'message' => 'No access'], 403);
        }

        $residents = Resident::where('room_id', $roomId)
            ->orderBy('name')
            ->get(['id', 'name', 'resident_code', 'rent_amount']);

        return response()->json(['success' => true, 'residents' => $residents]);
    }

    /* =========================================================
     |  STORE
     ========================================================= */

    public function store(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'resident_id'      => 'required|exists:residents,id',
            'month'            => 'required|integer|min:1|max:12',
            'year'             => 'required|integer|min:2020|max:2100',
            'rent_amount'      => 'required|numeric|min:0',
            'discount_amount'  => 'nullable|numeric|min:0|max:99999999.99|decimal:0,2',
            'fine_amount'      => 'nullable|numeric|min:0|max:99999999.99|decimal:0,2',
            'cash_paid_amount' => 'nullable|numeric|min:0|max:99999999.99|decimal:0,2',
            'upi_paid_amount'  => 'nullable|numeric|min:0|max:99999999.99|decimal:0,2',
            'payment_date'     => 'required|date_format:Y-m-d|before_or_equal:today',
            'transaction_id'   => 'nullable|string|max:255',
            'remark'           => 'nullable|string|max:1000',
        ]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'errors' => $validator->errors()], 422);
        }

        $resident = Resident::findOrFail($request->resident_id);

        $monthStart = Carbon::create(
            (int) $request->year,
            (int) $request->month,
            1
        )->startOfMonth();

        $monthEnd = $monthStart->copy()->endOfMonth();

        $hasStay = ResidentStay::where('resident_id', $resident->id)
            ->whereDate('join_date', '<=', $monthEnd->toDateString())
            ->where(function ($query) use ($monthStart) {
                $query->whereNull('vacate_date')
                    ->orWhereDate('vacate_date', '>=', $monthStart->toDateString());
            })
            ->exists();

        $existingPayment = Payment::where('resident_id', $resident->id)
            ->where('month', $request->month)
            ->where('year', $request->year)
            ->exists();

        // Allow editing an existing historical payment.
        // But do not create a new payment for a month without a stay.
        if (!$hasStay && !$existingPayment) {
            return response()->json([
                'success' => false,
                'message' => 'Resident did not stay during this month. Rent payment cannot be created.',
            ], 422);
        }

        if (!auth()->user()->hasAccessToHostel($resident->hostel_id)) {
            return response()->json(['success' => false, 'message' => 'No access'], 403);
        }

        DB::beginTransaction();
        try {
            Resident::whereKey($resident->id)->lockForUpdate()->firstOrFail();
            $savedPayment = Payment::where('resident_id', $resident->id)
                ->where('month', $request->month)->where('year', $request->year)->lockForUpdate()->first();
            if ($savedPayment) {
                DB::rollBack();
                return response()->json(['success' => false, 'message' => 'Payment already exists. Use Edit Payment and enter cumulative totals.'], 409);
            }
            $rent = $savedPayment ? (float) $savedPayment->rent_amount
                : ResidentStay::rentForMonth($resident->id, $monthStart);
            $discount = (float) ($request->discount_amount ?? 0);
            $fine     = (float) ($request->fine_amount ?? 0);
            $cash     = (float) ($request->cash_paid_amount ?? 0);
            $upi      = (float) ($request->upi_paid_amount ?? 0);

            // Date discount based on payment_date
            $dateDiscount = $this->getDateBasedDiscount(
                Carbon::parse($request->payment_date),
                $monthStart
            );

            /* ✅ DISCOUNT LOGIC:
             |  - Frontend discount > 0 → trust it (already combined manual + date)
             |  - Frontend discount = 0 → auto-apply date discount
             */
            if ($discount > 0) {
                $totalDiscount = $discount;                    // Frontend combined value
            } else {
                $totalDiscount = $discount + $dateDiscount;   // 0 + auto date
            }

            // Calculate in integer paise; reject unsupported excess credit.
            $gross = (int) round($rent * 100) + (int) round($fine * 100);
            $discountPaise = (int) round($totalDiscount * 100);
            $paidPaise = (int) round($cash * 100) + (int) round($upi * 100);
            $reference = trim((string) $request->transaction_id);
            $refs = array_values(array_filter(array_map(fn($ref) => strtoupper(trim($ref)), explode(',', $reference)), fn($ref) => $ref !== ''));
            if (count($refs) !== count(array_unique($refs))) {
                DB::rollBack();
                return response()->json(['success' => false, 'message' => 'Duplicate transaction reference in request.'], 422);
            }
            foreach ($refs as $ref) {
                if (!preg_match('/^[A-Z0-9_-]+$/D', $ref) || Payment::whereRaw("FIND_IN_SET(?, REPLACE(UPPER(COALESCE(transaction_id, '')), ' ', '')) > 0", [$ref])->exists()) {
                    DB::rollBack();
                    return response()->json(['success' => false, 'message' => 'Invalid or already used transaction reference.'], 422);
                }
            }
            $reference = implode(',', $refs);

            if ($discountPaise > $gross || $paidPaise > $gross - $discountPaise || ($upi > 0 && $reference === '')) {
                DB::rollBack();
                return response()->json(['success' => false, 'message' => 'Check discount, overpayment and UPI reference. Excess credit is not supported yet.'], 422);
            }
            $balancePaise = $gross - $discountPaise - $paidPaise;
            if ($balancePaise > 9999999999) {
                DB::rollBack();
                return response()->json(['success' => false, 'message' => 'Balance exceeds supported amount.'], 422);
            }
            $balance = $balancePaise / 100;
            $status = $balancePaise === 0 ? 'PAID' : ($paidPaise > 0 ? 'PARTIAL' : 'PENDING');

            $receiptNo = 'RCPT-' . date('Ymd') . '-' . strtoupper(Str::random(6));
            while (Payment::where('receipt_no', $receiptNo)->exists()) {
                $receiptNo = 'RCPT-' . date('Ymd') . '-' . strtoupper(Str::random(6));
            }

            $paymentType = $cash > 0 && $upi > 0
                ? 'both'
                : ($cash > 0 ? 'cash' : ($upi > 0 ? 'upi' : 'none'));

            $existing = Payment::where('resident_id', $resident->id)
                ->where('month', $request->month)
                ->where('year', $request->year)
                ->first();

            $payload = [
                'rent_amount'      => $rent,
                'discount_amount'  => $totalDiscount,
                'fine_amount'      => $fine,
                'cash_paid_amount' => $cash,
                'upi_paid_amount'  => $upi,
                'balance_amount'   => $balance,
                'payment_date'     => $request->payment_date,
                'transaction_id'   => $reference !== '' ? $reference : null,
                'payment_type'     => $paymentType,
                'remark'           => $request->remark,
                'status'           => $status,
            ];

            if ($existing) {
                $existing->update($payload);
                $payment = $existing;
            } else {
                $payment = Payment::create(array_merge($payload, [
                    'resident_id' => $resident->id,
                    'receipt_no'  => $receiptNo,
                    'month'       => $request->month,
                    'year'        => $request->year,
                ]));
            }

            DB::commit();

            $this->syncAccessAfterPayment($resident);

            // ✅ Response: applied discount info correct-a kaata
            $appliedDateDiscount = ($discount > 0) ? 0 : $dateDiscount;

            return response()->json([
                'success' => true,
                'message' => 'Payment saved! Receipt: ' . $payment->receipt_no
                    . ($appliedDateDiscount > 0 ? ' (Date discount ₹' . $appliedDateDiscount . ' applied)' : ''),
                'payment' => $payment,
                'date_discount_applied' => $appliedDateDiscount,
            ]);
        } catch (\Exception $e) {
            DB::rollBack();
            report($e);
            return response()->json(['success' => false, 'message' => 'Payment operation failed. Please check the logs.'], 500);
        }
    }

    /* =========================================================
     |  SHOW
     ========================================================= */

    public function show($id)
    {
        $payment = Payment::with(['resident.hostel', 'resident.room', 'resident.bed'])->findOrFail($id);

        if (!auth()->user()->hasAccessToHostel($payment->resident->hostel_id)) {
            return response()->json(['success' => false, 'message' => 'No access'], 403);
        }

        return response()->json(['success' => true, 'payment' => $payment]);
    }

    /* =========================================================
     |  UPDATE
     ========================================================= */

    public function update(Request $request, $id)
    {
        $payment = Payment::findOrFail($id);
        if (!auth()->user()->hasAccessToHostel($payment->resident->hostel_id)) {
            return response()->json(['success' => false, 'message' => 'No access'], 403);
        }

        $validator = Validator::make($request->all(), [
            'rent_amount'      => 'required|numeric|min:0',
            'discount_amount'  => 'nullable|numeric|min:0|max:99999999.99|decimal:0,2',
            'fine_amount'      => 'nullable|numeric|min:0|max:99999999.99|decimal:0,2',
            'cash_paid_amount' => 'nullable|numeric|min:0|max:99999999.99|decimal:0,2',
            'upi_paid_amount'  => 'nullable|numeric|min:0|max:99999999.99|decimal:0,2',
            'payment_date'     => 'required|date_format:Y-m-d|before_or_equal:today',
            'transaction_id'   => 'nullable|string|max:255',
            'remark'           => 'nullable|string|max:1000',
        ]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'errors' => $validator->errors()], 422);
        }

        DB::beginTransaction();
        try {
            Resident::whereKey($payment->resident_id)->lockForUpdate()->firstOrFail();
            $payment = Payment::whereKey($id)->lockForUpdate()->firstOrFail();
            $rent = (float) $payment->rent_amount;
            $discount = (float) ($request->discount_amount ?? 0);
            $fine     = (float) ($request->fine_amount ?? 0);
            $cash     = (float) ($request->cash_paid_amount ?? 0);
            $upi      = (float) ($request->upi_paid_amount ?? 0);

            // Date discount based on submitted payment_date
            $originalDateDisc = $this->getDateBasedDiscount(
                Carbon::parse($request->payment_date),
                Carbon::create((int) $payment->year, (int) $payment->month, 1)
            );

            /* ✅ DISCOUNT LOGIC (same as store):
             |  - Frontend discount > 0 → trust it (already combined manual + date)
             |  - Frontend discount = 0 → auto-apply date discount
             */
            if ($discount > 0) {
                $totalDiscount = $discount;                          // Frontend combined value
            } else {
                $totalDiscount = $discount + $originalDateDisc;     // 0 + auto date
            }

            // Calculate in integer paise; reject unsupported excess credit.
            $gross = (int) round($rent * 100) + (int) round($fine * 100);
            $discountPaise = (int) round($totalDiscount * 100);
            $paidPaise = (int) round($cash * 100) + (int) round($upi * 100);
            $reference = trim((string) $request->transaction_id);
            $refs = array_values(array_filter(array_map(fn($ref) => strtoupper(trim($ref)), explode(',', $reference)), fn($ref) => $ref !== ''));
            if (count($refs) !== count(array_unique($refs))) {
                DB::rollBack();
                return response()->json(['success' => false, 'message' => 'Duplicate transaction reference in request.'], 422);
            }
            foreach ($refs as $ref) {
                if (!preg_match('/^[A-Z0-9_-]+$/D', $ref) || Payment::whereRaw("FIND_IN_SET(?, REPLACE(UPPER(COALESCE(transaction_id, '')), ' ', '')) > 0", [$ref])->where('id', '!=', $payment->id)->exists()) {
                    DB::rollBack();
                    return response()->json(['success' => false, 'message' => 'Invalid or already used transaction reference.'], 422);
                }
            }
            $reference = implode(',', $refs);

            if ($discountPaise > $gross || $paidPaise > $gross - $discountPaise || ($upi > 0 && $reference === '')) {
                DB::rollBack();
                return response()->json(['success' => false, 'message' => 'Check discount, overpayment and UPI reference. Excess credit is not supported yet.'], 422);
            }
            $balancePaise = $gross - $discountPaise - $paidPaise;
            if ($balancePaise > 9999999999) {
                DB::rollBack();
                return response()->json(['success' => false, 'message' => 'Balance exceeds supported amount.'], 422);
            }
            $balance = $balancePaise / 100;
            $status = $balancePaise === 0 ? 'PAID' : ($paidPaise > 0 ? 'PARTIAL' : 'PENDING');

            $paymentType = $cash > 0 && $upi > 0
                ? 'both'
                : ($cash > 0 ? 'cash' : ($upi > 0 ? 'upi' : 'none'));

            $payment->update([
                'rent_amount'      => $rent,
                'discount_amount'  => $totalDiscount,
                'fine_amount'      => $fine,
                'cash_paid_amount' => $cash,
                'upi_paid_amount'  => $upi,
                'balance_amount'   => $balance,
                'payment_date'     => $request->payment_date,
                'transaction_id'   => $reference !== '' ? $reference : null,
                'payment_type'     => $paymentType,
                'remark'           => $request->remark,
                'status'           => $status,
            ]);

            DB::commit();

            $this->syncAccessAfterPayment($payment->resident);

            return response()->json([
                'success' => true,
                'message' => 'Payment updated!',
                'payment' => $payment,
            ]);
        } catch (\Exception $e) {
            DB::rollBack();
            report($e);
            return response()->json(['success' => false, 'message' => 'Payment operation failed. Please check the logs.'], 500);
        }
    }

    /* =========================================================
     |  DELETE
     ========================================================= */

    public function destroy($id)
    {
        $payment = Payment::findOrFail($id);
        if (!auth()->user()->hasAccessToHostel($payment->resident->hostel_id)) {
            return response()->json(['success' => false, 'message' => 'No access'], 403);
        }

        // ✅ FIX: resident-a delete-ku munnaadi store pannanum
        $resident = $payment->resident;
        $deleted = DB::transaction(function () use ($payment, $resident) {
            Resident::whereKey($resident->id)->lockForUpdate()->firstOrFail();
            $locked = Payment::whereKey($payment->id)->lockForUpdate()->firstOrFail();
            if ((float) $locked->cash_paid_amount > 0 || (float) $locked->upi_paid_amount > 0) {
                return false;
            }
            $locked->delete();
            return true;
        });
        if (!$deleted) {
            return response()->json(['success' => false, 'message' => 'Collected payments cannot be deleted. A reversal workflow is required.'], 422);
        }

        if ($resident) {
            $this->syncAccessAfterPayment($resident);
        }

        return response()->json(['success' => true, 'message' => 'Payment deleted!']);
    }

    /* =========================================================
     |  🔑 Auto-Sync Access
     ========================================================= */

    private function syncAccessAfterPayment(Resident $resident): void
    {
        // Rent collection must not change accommodation access.
    }

    private function isMonthFullyPaid(Resident $resident, int $month, int $year): bool
    {
        $payment = Payment::where('resident_id', $resident->id)
            ->where('month', $month)
            ->where('year', $year)
            ->first();

        if (!$payment) {
            return false;
        }

        $totalPaid = (float) $payment->cash_paid_amount + (float) $payment->upi_paid_amount;
        $balance   = (float) $payment->balance_amount;

        return $balance <= 0 && $totalPaid > 0;
    }
    public function syncAccessForBulkImport(Resident $resident): void
    {
        $this->syncAccessAfterPayment($resident);
    }
}
