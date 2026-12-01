<?php

namespace App\Http\Controllers;

use App\Models\Hostel;
use App\Models\Payment;
use App\Models\Resident;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use App\Models\ResidentStay;

class PublicPaymentController extends Controller
{
    /**
     * Flat date-based discount rules (MUST MATCH PaymentController)
     *   Day 1-5   → ₹250
     *   Day 6-10  → ₹125
     *   Day 11+   → ₹0
     */
    private const DATE_DISCOUNT_1_5  = 250.0;
    private const DATE_DISCOUNT_6_10 = 125.0;

    /* =========================================================
     |  PAGES
     ========================================================= */

    public function show(string $encodedHostelId)
    {
        $hostel = $this->resolveHostel($encodedHostelId);
        if (!$hostel) {
            abort(404, 'Invalid payment link');
        }

        return view('public.payment-lookup', compact('hostel', 'encodedHostelId'));
    }

    public function success(Request $request)
    {
        $orderId = (string) $request->query('order', '');

        $success = $orderId !== '' && $this->isOrderAlreadyApplied($orderId);

        return view('public.payment-success', [
            'success' => $success,
            'orderId' => $orderId,
        ]);
    }

    public function index()
    {
        $user = auth()->user();
        if (!$user) {
            abort(403);
        }

        $hostelQuery = Hostel::orderBy('hostel_name');

        $isAdmin = method_exists($user, 'isAdmin') ? $user->isAdmin() : false;

        if (!$isAdmin) {
            $ids = is_array($user->hostel_ids ?? null)
                ? $user->hostel_ids
                : (array) ($user->hostel_ids ?? []);

            $hostelQuery->whereIn('id', $ids ?: [0]);
        }

        $links = $hostelQuery->get()->map(function ($hostel) {
            $encoded = Crypt::encryptString($hostel->id);
            $url     = url('/pay/' . $encoded);
            $selfUrl = url('/self-pay/' . $encoded);

            return [
                'id'           => $hostel->id,
                'name'         => $hostel->hostel_name,
                'code'         => $hostel->hostel_code,
                'type'         => $hostel->hostel_type,
                'status'       => $hostel->status,
                'phone'        => $hostel->phone,
                'upi_id'       => $hostel->upi_id,
                'url'          => $url,
                'qr'           => 'https://api.qrserver.com/v1/create-qr-code/?size=250x250&data=' . urlencode($url),
                // 🔑 NEW — self-pay (no gateway) link
                'self_pay_url' => $selfUrl,
                'self_pay_qr'  => 'https://api.qrserver.com/v1/create-qr-code/?size=250x250&data=' . urlencode($selfUrl),
            ];
        });

        return view('public.index', compact('links'));
    }

    /* =========================================================
     |  LOOKUP (AJAX) — gateway flow
     ========================================================= */

    public function lookup(Request $request, string $encodedHostelId)
    {
        $hostel = $this->resolveHostel($encodedHostelId);
        if (!$hostel) {
            return response()->json(['success' => false, 'message' => 'Invalid link'], 400);
        }

        $request->validate(['phone' => 'required|string|min:10|max:15']);

        $resident = $this->findResident($hostel->id, $request->phone);
        if (!$resident) {
            return response()->json([
                'success' => false,
                'message' => 'No active resident found with this mobile number in this hostel.',
            ]);
        }

        $asOf = Carbon::now(config('app.timezone', 'Asia/Kolkata'));
        $dues = $this->calculateDues($resident, $asOf);

        return response()->json([
            'success'  => true,
            'resident' => [
                'id'           => $resident->id,
                'name'         => $resident->name,
                'code'         => $resident->resident_code,
                'phone'        => $resident->phone,
                'hostel_name'  => $hostel->hostel_name,
                'room_no'      => $resident->room->room_no ?? 'N/A',
                'bed_no'       => $resident->bed->bed_no ?? 'N/A',
                'joining_date' => Carbon::parse($resident->joining_date)->format('d M Y'),
                'rent_amount'  => (float) $resident->rent_amount,
            ],
            'current_month'    => $dues['current_month'],
            'previous_pending' => $dues['previous_pending'],
            'total_due'        => $dues['total_due'],
            'can_pay'          => $dues['total_due'] > 0,
        ]);
    }

    /* =========================================================
     |  INITIATE PAYMENT (gateway)
     ========================================================= */

    public function initiate(Request $request, string $encodedHostelId)
    {
        $hostel = $this->resolveHostel($encodedHostelId);
        if (!$hostel) {
            return response()->json(['success' => false, 'message' => 'Invalid link'], 400);
        }

        $request->validate(['phone' => 'required|string|min:10|max:15']);

        $resident = $this->findResident($hostel->id, $request->phone);
        if (!$resident) {
            return response()->json(['success' => false, 'message' => 'Resident not found.'], 404);
        }

        $asOf = Carbon::now(config('app.timezone', 'Asia/Kolkata'));
        $dues = $this->calculateDues($resident, $asOf);

        if ($dues['total_due'] <= 0) {
            return response()->json(['success' => false, 'message' => 'No balance due. Nothing to pay.']);
        }

        $orderId = 'PG-' . $resident->id . '-' . now()->format('ymdHis') . '-' . strtoupper(Str::random(4));

        $gateway = $this->buildGatewayRequest($orderId, $dues['total_due'], $resident);

        return response()->json([
            'success'      => true,
            'order_id'     => $orderId,
            'mode'         => 'redirect',
            'redirect_url' => null,
            'upi_link'     => null,
            'qr_code'      => null,
            'gateway'      => $gateway,
        ]);
    }

    /* =========================================================
     |  CALLBACK
     ========================================================= */

    public function callback(Request $request)
    {
        $data = $request->all();
        Log::info('Axis callback received', $data);

        $parsed = $this->verifyCallback($data);
        if (!$parsed) {
            Log::warning('Axis callback signature invalid', $data);
            abort(400, 'Invalid signature');
        }

        $orderId = (string) ($parsed['order_id'] ?? '');
        if ($orderId === '') {
            abort(400, 'Missing order id');
        }

        $order = $this->parseOrderId($orderId);
        if (!$order) {
            abort(404, 'Unknown order');
        }

        $resident = Resident::with('hostel')->find($order['resident_id']);
        if (!$resident) {
            abort(404, 'Unknown resident');
        }

        $applied = false;

        if ($parsed['success'] && $parsed['amount'] > 0) {
            $lock = Cache::lock('axis-order-' . $orderId, 30);

            if ($lock->get()) {
                try {
                    DB::transaction(function () use ($orderId, $order, $resident, $parsed, &$applied) {
                        if ($this->isOrderAlreadyApplied($orderId)) {
                            return;
                        }

                        $applied = $this->applyPaymentToLedger(
                            $resident,
                            $orderId,
                            (float) $parsed['amount'],
                            $parsed['gateway_txn_id'],
                            $order['started_at']
                        );
                    });
                } finally {
                    $lock->release();
                }
            }
        } else {
            Log::info('Axis payment not successful', ['order' => $orderId, 'data' => $data]);
        }

        if ($applied) {
            $this->syncAccessAfterPayment($resident);
        }

        if (!$request->expectsJson()) {
            return redirect()->route('public.payment.success', ['order' => $orderId]);
        }

        return response()->json(['success' => true]);
    }

    /* =========================================================
     |  AXIS BANK SPECIFIC
     ========================================================= */

    private function buildGatewayRequest(string $orderId, float $amount, Resident $resident): array
    {
        $fields = [
            'merchant_id'    => config('services.axis.merchant_id'),
            'order_id'       => $orderId,
            'amount'         => number_format($amount, 2, '.', ''),
            'currency'       => config('services.axis.currency', 'INR'),
            'customer_name'  => $resident->name,
            'customer_phone' => preg_replace('/\D/', '', (string) $resident->phone),
            'return_url'     => url(config('services.axis.return_url', '/pay/callback/axis')),
        ];

        $fields['signature'] = $this->sign($fields);

        return [
            'url'    => config('services.axis.payment_url'),
            'method' => 'POST',
            'fields' => $fields,
        ];
    }

    private function verifyCallback(array $data): ?array
    {
        $received = (string) ($data['signature'] ?? '');

        $payload = [];
        foreach ($data as $key => $value) {
            if ($key === 'signature' || $key === '_token') {
                continue;
            }
            if (is_scalar($value) || $value === null) {
                $payload[$key] = $value;
            }
        }

        if ($received === '' || !hash_equals($this->sign($payload), $received)) {
            return null;
        }

        return [
            'order_id'       => $data['order_id'] ?? null,
            'amount'         => (float) ($data['amount'] ?? 0),
            'gateway_txn_id' => $data['txn_id'] ?? null,
            'success'        => strtoupper((string) ($data['status'] ?? '')) === 'SUCCESS',
        ];
    }

    private function sign(array $fields): string
    {
        ksort($fields);

        $parts = [];
        foreach ($fields as $k => $v) {
            $parts[] = $k . '=' . (is_scalar($v) || $v === null ? (string) $v : json_encode($v));
        }

        return hash_hmac('sha256', implode('|', $parts), (string) config('services.axis.secret_key'));
    }

    /* =========================================================
     |  ORDER ID HELPERS
     ========================================================= */

    private function parseOrderId(string $orderId): ?array
    {
        if (!preg_match('/^PG-(\d+)-(\d{12})-[A-Z0-9]{4}$/', $orderId, $m)) {
            return null;
        }

        try {
            $startedAt = Carbon::createFromFormat('ymdHis', $m[2], config('app.timezone', 'Asia/Kolkata'));
        } catch (\Exception $e) {
            return null;
        }

        return [
            'resident_id' => (int) $m[1],
            'started_at'  => $startedAt,
        ];
    }

    private function isOrderAlreadyApplied(string $orderId): bool
    {
        $needle = addcslashes($orderId, '%_\\');

        return Payment::where('remark', 'LIKE', '%Online ' . $needle . '%')->exists();
    }

    /* =========================================================
     |  DATE DISCOUNT  (single source of truth — same as PaymentController)
     ========================================================= */

    private function getDateBasedDiscount(?Carbon $asOf = null): float
    {
        $day = (int) ($asOf ?? Carbon::now())->day;

        if ($day >= 1 && $day <= 5) {
            return self::DATE_DISCOUNT_1_5;
        }
        if ($day >= 6 && $day <= 10) {
            return self::DATE_DISCOUNT_6_10;
        }

        return 0.0;
    }

    /**
     * Resolve discount for a month.
     *
     * MUST BE IDENTICAL to PaymentController::resolveDiscount().
     */
    private function resolveDiscount(
        float $storedDiscount,
        bool $hasRow,
        bool $isFullyPaid,
        Carbon $asOf
    ): array {
        $dateDiscount = $this->getDateBasedDiscount($asOf);

        if (!$hasRow) {
            return [
                'date'    => $dateDiscount,
                'total'   => $dateDiscount,
                'applied' => $dateDiscount,
                'manual'  => 0.0,
            ];
        }

        if ($isFullyPaid) {
            return [
                'date'    => $dateDiscount,
                'total'   => $storedDiscount,
                'applied' => 0.0,
                'manual'  => $storedDiscount,
            ];
        }

        $total  = max($storedDiscount, $dateDiscount);
        $manual = max(0, $total - $dateDiscount);

        return [
            'date'    => $dateDiscount,
            'total'   => $total,
            'applied' => max(0, $total - $storedDiscount),
            'manual'  => $manual,
        ];
    }

    /* =========================================================
     |  DUES CALCULATION
     ========================================================= */


    private function calculateDues(Resident $resident, Carbon $asOf): array
    {
        $currentMonth = (int) $asOf->month;
        $currentYear  = (int) $asOf->year;

        $currentMonthStart = Carbon::create(
            $currentYear,
            $currentMonth,
            1
        )->startOfMonth();

        $currentMonthEnd = $currentMonthStart->copy()->endOfMonth();

        $allocations = [];
        $previousMonths = [];
        $previousPending = 0;

        /*
    |--------------------------------------------------------------------------
    | Load Existing Payments
    |--------------------------------------------------------------------------
    */

        $paymentsByMonth = Payment::where('resident_id', $resident->id)
            ->get()
            ->groupBy(function ($payment) {
                return $payment->year . '-' .
                    str_pad($payment->month, 2, '0', STR_PAD_LEFT);
            });

        /*
    |--------------------------------------------------------------------------
    | Load Resident Stay History
    |--------------------------------------------------------------------------
    */

        $stays = ResidentStay::where('resident_id', $resident->id)
            ->orderBy('join_date')
            ->get();

        /*
    |--------------------------------------------------------------------------
    | Find Stay For A Particular Month
    |--------------------------------------------------------------------------
    */

        $getStayForMonth = function (Carbon $monthDate) use ($stays) {

            $monthStart = $monthDate->copy()->startOfMonth();
            $monthEnd = $monthDate->copy()->endOfMonth();

            return $stays
                ->filter(function ($stay) use ($monthStart, $monthEnd) {

                    $joinDate = Carbon::parse($stay->join_date);

                    $vacateDate = $stay->vacate_date
                        ? Carbon::parse($stay->vacate_date)
                        : null;

                    return $joinDate->lte($monthEnd)
                        && (
                            !$vacateDate ||
                            $vacateDate->gte($monthStart)
                        );
                })
                ->sortByDesc('join_date')
                ->first();
        };

        /*
    |--------------------------------------------------------------------------
    | PREVIOUS MONTH DUES
    |--------------------------------------------------------------------------
    |
    | Existing payment:
    |     Use saved balance_amount.
    |
    | No payment + Stay exists:
    |     Calculate full month's rent.
    |
    | No payment + No Stay:
    |     No rent.
    |
    */

        $cursor = Carbon::parse($resident->joining_date)->startOfMonth();

        while ($cursor->lt($currentMonthStart)) {

            $monthKey = $cursor->format('Y-m');

            $payments = $paymentsByMonth->get($monthKey, collect());

            $stay = $getStayForMonth($cursor);

            $due = 0;
            $monthRent = 0;
            $monthFine = 0;
            $monthDiscount = 0;

            if ($payments->isNotEmpty()) {

                // Preserve previously saved payment balances.
                $due = (float) $payments->sum('balance_amount');

                $monthRent = (float) $payments->sum('rent_amount');
                $monthFine = (float) $payments->sum('fine_amount');
                $monthDiscount = (float) $payments->sum('discount_amount');
            } elseif ($stay) {

                // Charge only when Stay History confirms occupancy.
                $monthRent = (float) (
                    $stay->rent_amount ?? $resident->rent_amount
                );

                // No new date discount for previous unrecorded months.
                $due = max(0, $monthRent);
            }

            if ($due > 0) {

                $due = round($due, 2);

                $previousPending += $due;

                $previousMonths[] = [
                    'label' => $cursor->format('F Y'),
                    'amount' => $due,
                ];

                $allocations[] = [
                    'month' => (int) $cursor->month,
                    'year' => (int) $cursor->year,
                    'amount' => $due,
                    'discount' => $monthDiscount,
                    'rent' => $monthRent,
                    'fine' => $monthFine,
                ];
            }

            $cursor->addMonth();
        }

        /*
    |--------------------------------------------------------------------------
    | CURRENT MONTH PAYMENTS
    |--------------------------------------------------------------------------
    */

        $currentMonthKey = $currentMonthStart->format('Y-m');

        $currentPayments = $paymentsByMonth->get(
            $currentMonthKey,
            collect()
        );

        $currentStay = $getStayForMonth($currentMonthStart);

        $hasRow = $currentPayments->isNotEmpty();
        $hasStay = (bool) $currentStay;

        $paid = 0;
        $storedDiscount = 0;
        $fine = 0;
        $rent = 0;
        $savedBalance = 0;

        foreach ($currentPayments as $payment) {

            $paid +=
                (float) $payment->cash_paid_amount +
                (float) $payment->upi_paid_amount;

            $storedDiscount += (float) $payment->discount_amount;
            $fine += (float) $payment->fine_amount;
            $rent += (float) $payment->rent_amount;
            $savedBalance += (float) $payment->balance_amount;
        }

        /*
    |--------------------------------------------------------------------------
    | CURRENT MONTH RENT AND DISCOUNT
    |--------------------------------------------------------------------------
    */

        $dateDiscount = 0;
        $totalDiscount = 0;
        $appliedDateDiscount = 0;
        $manualDiscount = 0;

        if ($hasRow) {

            /*
         * Existing payment record:
         * Never replace its saved rent, discount or balance
         * with newly calculated values.
         */

            $totalDiscount = $storedDiscount;
            $manualDiscount = $storedDiscount;

            $currentDue = max(
                0,
                $rent + $fine - $storedDiscount
            );

            // Saved balance is authoritative.
            $currentBalance = max(0, $savedBalance);

            // Current date discount is not applied again.
            $dateDiscount = $this->getDateBasedDiscount($asOf);
            $appliedDateDiscount = 0;
        } elseif ($hasStay) {

            /*
         * No payment record:
         * Use the rent snapshot from Stay History.
         */

            $rent = (float) (
                $currentStay->rent_amount ?? $resident->rent_amount
            );

            $dateDiscount = $this->getDateBasedDiscount($asOf);

            $totalDiscount = $dateDiscount;
            $appliedDateDiscount = $dateDiscount;
            $manualDiscount = 0;

            $currentDue = max(
                0,
                $rent - $totalDiscount
            );

            $currentBalance = $currentDue;
        } else {

            // No stay and no payment record.
            $rent = 0;
            $fine = 0;
            $paid = 0;

            $dateDiscount = 0;
            $totalDiscount = 0;
            $appliedDateDiscount = 0;
            $manualDiscount = 0;

            $currentDue = 0;
            $currentBalance = 0;
        }

        /*
    |--------------------------------------------------------------------------
    | CURRENT MONTH ALLOCATION
    |--------------------------------------------------------------------------
    */

        if ($currentBalance > 0) {

            $allocations[] = [
                'month' => $currentMonth,
                'year' => $currentYear,
                'amount' => round($currentBalance, 2),
                'discount' => round($totalDiscount, 2),
                'rent' => round($rent, 2),
                'fine' => round($fine, 2),
            ];
        }

        /*
    |--------------------------------------------------------------------------
    | CURRENT MONTH STATUS
    |--------------------------------------------------------------------------
    */

        if (!$hasStay && !$hasRow) {

            $status = 'NO_STAY';
        } elseif (!$hasRow) {

            $status = 'UNPAID';
        } elseif ($currentBalance > 0) {

            $status = 'PARTIAL';
        } else {

            $status = 'PAID';
        }

        /*
    |--------------------------------------------------------------------------
    | DEBUG LOG
    |--------------------------------------------------------------------------
    */

        Log::info('Stay History calculateDues', [
            'resident_id' => $resident->id,
            'as_of' => $asOf->toDateTimeString(),

            'has_stay' => $hasStay,
            'has_payment' => $hasRow,

            'rent' => round($rent, 2),
            'discount' => round($totalDiscount, 2),
            'fine' => round($fine, 2),
            'paid' => round($paid, 2),

            'previous_pending' => round($previousPending, 2),
            'current_due' => round($currentDue, 2),
            'current_balance' => round($currentBalance, 2),

            'status' => $status,
        ]);

        /*
    |--------------------------------------------------------------------------
    | RETURN
    |--------------------------------------------------------------------------
    */

        return [
            'current_month' => [
                'month' => $currentMonthStart->format('F Y'),
                'rent' => round($rent, 2),

                'manual_discount' => round($manualDiscount, 2),
                'date_discount' => round($dateDiscount, 2),
                'applied_date_discount' => round($appliedDateDiscount, 2),
                'total_discount' => round($totalDiscount, 2),

                'fine' => round($fine, 2),
                'paid' => round($paid, 2),

                'balance' => round($currentBalance, 2),
                'due' => round($currentDue, 2),

                'status' => $status,
                'has_stay' => $hasStay,
            ],

            'previous_pending' => [
                'total' => round($previousPending, 2),
                'months' => $previousMonths,
            ],

            'total_due' => round(
                $previousPending + $currentBalance,
                2
            ),

            'allocations' => $allocations,
        ];
    }


    /* =========================================================
     |  APPLY PAYMENT (gateway callback)
     ========================================================= */

    private function applyPaymentToLedger(
        Resident $resident,
        string $orderId,
        float $paidAmount,
        ?string $gatewayTxnId,
        Carbon $startedAt
    ): bool {
        $dues      = $this->calculateDues($resident, $startedAt);
        $remaining = round($paidAmount, 2);
        $credited  = false;

        foreach ($dues['allocations'] as $alloc) {
            if ($remaining <= 0) {
                break;
            }

            $credit = min($remaining, (float) $alloc['amount']);
            if ($credit <= 0) {
                continue;
            }

            $payment = Payment::where('resident_id', $resident->id)
                ->where('month', $alloc['month'])
                ->where('year', $alloc['year'])
                ->lockForUpdate()
                ->first();

            if ($payment) {
                $credit = min($credit, (float) $payment->balance_amount);
                if ($credit <= 0) {
                    continue;
                }

                $balance = max(0, (float) $payment->balance_amount - $credit);
                $cash    = (float) $payment->cash_paid_amount;
                $upi     = (float) $payment->upi_paid_amount + $credit;

                $payment->update([
                    'upi_paid_amount' => $upi,
                    'balance_amount'  => $balance,
                    'payment_type'    => $cash > 0 ? 'both' : 'upi',
                    'transaction_id'  => $gatewayTxnId ?: $orderId,
                    'status'          => $balance > 0 ? 'PARTIAL' : 'PAID',
                    'remark'          => trim(($payment->remark ? $payment->remark . ' | ' : '') . 'Online ' . $orderId),
                ]);
            } else {
                $payable = max(0, (float) $alloc['rent'] + (float) $alloc['fine'] - (float) $alloc['discount']);
                $balance = max(0, $payable - $credit);

                do {
                    $receiptNo = 'RCPT-' . date('Ymd') . '-' . strtoupper(Str::random(6));
                } while (Payment::where('receipt_no', $receiptNo)->exists());

                Payment::create([
                    'resident_id'      => $resident->id,
                    'month'            => $alloc['month'],
                    'year'             => $alloc['year'],
                    'receipt_no'       => $receiptNo,
                    'rent_amount'      => $alloc['rent'],
                    'discount_amount'  => $alloc['discount'],
                    'fine_amount'      => $alloc['fine'],
                    'cash_paid_amount' => 0,
                    'upi_paid_amount'  => $credit,
                    'balance_amount'   => $balance,
                    'payment_date'     => now()->toDateString(),
                    'transaction_id'   => $gatewayTxnId ?: $orderId,
                    'payment_type'     => 'upi',
                    'remark'           => 'Online ' . $orderId,
                    'status'           => $balance > 0 ? 'PARTIAL' : 'PAID',
                ]);
            }

            $remaining = round($remaining - $credit, 2);
            $credited  = true;
        }

        if ($remaining > 0) {
            Log::warning('Axis surplus not allocated', [
                'order'    => $orderId,
                'resident' => $resident->id,
                'surplus'  => $remaining,
            ]);
        }

        return $credited;
    }

    /* =========================================================
     |  AUTO-SYNC ACCESS
     ========================================================= */

    private function syncAccessAfterPayment(?Resident $resident): void
    {
        if (!$resident) {
            return;
        }

        try {
            $resident->refresh();
            $resident->load('hostel');

            if ($resident->status !== 'ACTIVE') {
                return;
            }
            if (!$resident->hostel || !$resident->hostel->biometric_device_id) {
                return;
            }

            $now      = now();
            $prevDate = $now->copy()->subMonthNoOverflow();

            $currentPaid = $this->isMonthFullyPaid($resident->id, (int) $now->month, (int) $now->year);

            $joinDate        = $resident->joining_date ? Carbon::parse($resident->joining_date) : null;
            $joinedThisMonth = $joinDate
                && $joinDate->year === (int) $now->year
                && $joinDate->month === (int) $now->month;

            $prevPaid = $joinedThisMonth
                ? true
                : $this->isMonthFullyPaid($resident->id, (int) $prevDate->month, (int) $prevDate->year);

            $shouldUnblock = $currentPaid && $prevPaid;

            Log::info('Public payment access sync', [
                'resident_id'    => $resident->id,
                'current_paid'   => $currentPaid,
                'prev_paid'      => $prevPaid,
                'should_unblock' => $shouldUnblock,
            ]);

            /** @var \App\Http\Controllers\EsslController $essl */
            $essl = app(EsslController::class);
            $essl->syncResidentAccess($resident, !$shouldUnblock);
        } catch (\Throwable $e) {
            Log::error('Public syncAccessAfterPayment failed', [
                'resident_id' => $resident->id,
                'error'       => $e->getMessage(),
            ]);
        }
    }

    private function isMonthFullyPaid(int $residentId, int $month, int $year): bool
    {
        $payment = Payment::where('resident_id', $residentId)
            ->where('month', $month)
            ->where('year', $year)
            ->first();

        if (!$payment) {
            return false;
        }

        $totalPaid = (float) $payment->cash_paid_amount + (float) $payment->upi_paid_amount;

        return (float) $payment->balance_amount <= 0 && $totalPaid > 0;
    }

    /* =========================================================
     |  HELPERS
     ========================================================= */

    private function resolveHostel(string $encodedHostelId): ?Hostel
    {
        try {
            $id = Crypt::decryptString($encodedHostelId);
        } catch (\Exception $e) {
            return null;
        }

        return $id !== null ? Hostel::find($id) : null;
    }

    /**
     * Find active resident by phone in a hostel.
     * Handles: status case-insensitive, phone with spaces/dashes/+91, last-10 match.
     */
    private function findResident(int|string $hostelId, string $rawPhone): ?Resident
    {
        $phone  = preg_replace('/[^0-9]/', '', $rawPhone);
        $last10 = substr($phone, -10);

        Log::info('findResident debug', [
            'hostel_id' => $hostelId,
            'raw'       => $rawPhone,
            'clean'     => $phone,
            'last10'    => $last10,
        ]);

        // Try 1: exact or LIKE on last-10, status case-insensitive
        $resident = Resident::with(['room', 'bed'])
            ->where('hostel_id', $hostelId)
            ->whereRaw('UPPER(status) = ?', ['ACTIVE'])
            ->where(function ($q) use ($phone, $last10) {
                $q->where('phone', $phone)
                    ->orWhere('phone', 'LIKE', "%{$last10}%");
            })
            ->first();

        if ($resident) {
            return $resident;
        }

        // Try 2: normalized DB phone (strip spaces, dashes, +91, +)
        $resident = Resident::with(['room', 'bed'])
            ->where('hostel_id', $hostelId)
            ->whereRaw('UPPER(status) = ?', ['ACTIVE'])
            ->whereRaw(
                "REPLACE(REPLACE(REPLACE(REPLACE(phone, ' ', ''), '-', ''), '+91', ''), '+', '') LIKE ?",
                ["%{$last10}%"]
            )
            ->first();

        if ($resident) {
            Log::info('findResident: matched via normalized phone', ['resident_id' => $resident->id]);
            return $resident;
        }

        // Debug: log candidates (ignoring status) so you can see what's in DB
        $candidates = Resident::where('hostel_id', $hostelId)
            ->where('phone', 'LIKE', "%{$last10}%")
            ->get(['id', 'name', 'phone', 'status', 'hostel_id'])
            ->toArray();

        Log::warning('findResident: no match', [
            'hostel_id'  => $hostelId,
            'last10'     => $last10,
            'candidates' => $candidates,
        ]);

        return null;
    }

    /* =========================================================
     |  SELF PAYMENT ENTRY (NEW — no gateway, manual UTR)
     ========================================================= */

    public function selfPayPage(string $encodedHostelId)
    {
        $hostel = $this->resolveHostel($encodedHostelId);
        if (!$hostel) {
            abort(404, 'Invalid payment link');
        }

        return view('public.self-pay', compact('hostel', 'encodedHostelId'));
    }

    public function selfPayLookup(Request $request, string $encodedHostelId)
    {
        $hostel = $this->resolveHostel($encodedHostelId);
        if (!$hostel) {
            return response()->json(['success' => false, 'message' => 'Invalid link'], 400);
        }

        $request->validate([
            'phone'        => 'required|string|min:10|max:15',
            'payment_date' => 'nullable|date|before_or_equal:today',
        ]);

        $resident = $this->findResident($hostel->id, $request->phone);
        if (!$resident) {
            return response()->json([
                'success' => false,
                'message' => 'No active resident found with this mobile number in this hostel.',
            ]);
        }

        // 🔑 Date from form (fallback to today)
        $asOf = $request->filled('payment_date')
            ? Carbon::parse($request->payment_date, config('app.timezone', 'Asia/Kolkata'))->startOfDay()
            : Carbon::now(config('app.timezone', 'Asia/Kolkata'));

        $dues = $this->calculateDues($resident, $asOf);

        return response()->json([
            'success'   => true,
            'as_of'     => $asOf->format('d M Y'),
            'as_of_day' => $asOf->day,
            'resident'  => [
                'id'           => $resident->id,
                'name'         => $resident->name,
                'code'         => $resident->resident_code,
                'phone'        => $resident->phone,
                'hostel_name'  => $hostel->hostel_name,
                'room_no'      => $resident->room->room_no ?? 'N/A',
                'bed_no'       => $resident->bed->bed_no ?? 'N/A',
                'joining_date' => Carbon::parse($resident->joining_date)->format('d M Y'),
                'rent_amount'  => (float) $resident->rent_amount,
            ],
            'current_month'    => $dues['current_month'],
            'previous_pending' => $dues['previous_pending'],
            'total_due'        => $dues['total_due'],
            'can_pay'          => $dues['total_due'] > 0,
        ]);
    }

    public function selfPaySubmit(Request $request, string $encodedHostelId)
    {
        $hostel = $this->resolveHostel($encodedHostelId);
        if (!$hostel) {
            return response()->json(['success' => false, 'message' => 'Invalid link'], 400);
        }

        $data = $request->validate([
            'phone'          => 'required|string|min:10|max:15',
            'amount'         => 'required|numeric|min:1',
            'transaction_id' => 'required|string|min:6|max:100',
            'note'           => 'nullable|string|max:255',
            'payment_date'   => 'required|date|before_or_equal:today',
        ]);

        $resident = $this->findResident($hostel->id, $data['phone']);
        if (!$resident) {
            return response()->json(['success' => false, 'message' => 'Resident not found.'], 404);
        }

        // Duplicate UTR check within hostel
        $dup = Payment::whereHas('resident', fn($q) => $q->where('hostel_id', $hostel->id))
            ->where('transaction_id', $data['transaction_id'])
            ->exists();
        if ($dup) {
            return response()->json([
                'success' => false,
                'message' => 'This transaction ID was already submitted.',
            ], 422);
        }

        $asOf = Carbon::parse($data['payment_date'], config('app.timezone', 'Asia/Kolkata'))->startOfDay();
        $dues = $this->calculateDues($resident, $asOf);

        if ($dues['total_due'] <= 0) {
            return response()->json(['success' => false, 'message' => 'No balance due for this date.']);
        }

        $amount = round((float) $data['amount'], 2);
        if ($amount > $dues['total_due'] + 0.01) {
            return response()->json([
                'success' => false,
                'message' => 'Amount exceeds total due of ₹' . number_format($dues['total_due'], 2),
            ], 422);
        }

        DB::beginTransaction();
        try {
            $remaining   = $amount;
            $touched     = [];
            $tag         = '[SELF-PAY-PENDING] ';
            $paymentDate = Carbon::parse($data['payment_date'])->toDateString();

            foreach ($dues['allocations'] as $alloc) {
                if ($remaining <= 0) break;

                $credit = min($remaining, (float) $alloc['amount']);
                if ($credit <= 0) continue;

                $payment = Payment::where('resident_id', $resident->id)
                    ->where('month', $alloc['month'])
                    ->where('year', $alloc['year'])
                    ->lockForUpdate()
                    ->first();

                if ($payment) {
                    $credit = min($credit, (float) $payment->balance_amount);
                    if ($credit <= 0) continue;

                    $balance = max(0, (float) $payment->balance_amount - $credit);

                    $newRemark = substr(
                        $tag . 'UPI ' . $data['transaction_id']
                            . ($data['note'] ? ' | ' . $data['note'] : '')
                            . ($payment->remark ? ' | ' . $payment->remark : ''),
                        0,
                        255
                    );

                    $payment->update([
                        'upi_paid_amount' => (float) $payment->upi_paid_amount + $credit,
                        'balance_amount'  => $balance,
                        'payment_type'    => ((float) $payment->cash_paid_amount > 0) ? 'both' : 'upi',
                        'transaction_id'  => $data['transaction_id'],
                        'status'          => $balance > 0 ? 'PARTIAL' : 'PAID',
                        'remark'          => $newRemark,
                    ]);
                    $touched[] = $payment->id;
                } else {
                    $payable = max(
                        0,
                        (float) ($alloc['rent'] ?? 0)
                            + (float) ($alloc['fine'] ?? 0)
                            - (float) ($alloc['discount'] ?? 0)
                    );
                    $balance = max(0, $payable - $credit);

                    do {
                        $receiptNo = 'RCPT-' . date('Ymd') . '-' . strtoupper(Str::random(6));
                    } while (Payment::where('receipt_no', $receiptNo)->exists());

                    $payment = Payment::create([
                        'resident_id'      => $resident->id,
                        'month'            => $alloc['month'],
                        'year'             => $alloc['year'],
                        'receipt_no'       => $receiptNo,
                        'rent_amount'      => $alloc['rent'] ?? $resident->rent_amount,
                        'discount_amount'  => $alloc['discount'] ?? 0,
                        'fine_amount'      => $alloc['fine'] ?? 0,
                        'cash_paid_amount' => 0,
                        'upi_paid_amount'  => $credit,
                        'balance_amount'   => $balance,
                        'payment_date'     => $paymentDate,
                        'transaction_id'   => $data['transaction_id'],
                        'payment_type'     => 'upi',
                        'status'           => $balance > 0 ? 'PARTIAL' : 'PAID',
                        'remark'           => substr(
                            $tag . 'UPI ' . $data['transaction_id']
                                . ($data['note'] ? ' | ' . $data['note'] : ''),
                            0,
                            255
                        ),
                    ]);

                    $touched[] = $payment->id;
                }

                $remaining = round($remaining - $credit, 2);
            }

            if (empty($touched)) {
                DB::rollBack();
                return response()->json([
                    'success' => false,
                    'message' => 'Nothing could be credited. Please check amount / dues.',
                ], 422);
            }

            DB::commit();

            return response()->json([
                'success'     => true,
                'message'     => 'Payment submitted. Admin will verify shortly.',
                'receipt_ids' => $touched,
            ]);
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('Self-pay submit failed', [
                'err'  => $e->getMessage(),
                'line' => $e->getLine(),
                'file' => basename($e->getFile()),
                'data' => $data,
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Server error. Try again.',
            ], 500);
        }
    }
}
