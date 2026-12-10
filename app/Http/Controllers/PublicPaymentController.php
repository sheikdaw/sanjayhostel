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

        abort_unless(config('services.axis.enabled', false) && config('services.axis.secret_key') && config('services.axis.merchant_id') && filter_var(config('services.axis.payment_url'), FILTER_VALIDATE_URL) && parse_url(config('services.axis.payment_url'), PHP_URL_SCHEME) === 'https', 503, 'Gateway not configured or verified.');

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
        abort_unless(config('services.axis.enabled', false) && config('services.axis.secret_key'), 503);
        $parsed = $this->verifyCallback($request->all());
        abort_unless($parsed, 400, 'Invalid signature');
        $orderId = (string) $parsed['order_id'];
        $order = $this->parseOrderId($orderId);
        abort_unless($order, 400, 'Invalid order');
        if (!$parsed['success']) {
            return response()->json(['success' => false, 'message' => 'Payment not confirmed'], 422);
        }
        $txn = strtoupper((string) $parsed['gateway_txn_id']);
        abort_unless(preg_match('/^[A-Z0-9_-]{6,100}$/D', $txn) && $parsed['amount'] > 0, 422);
        // Independent provider confirmation is mandatory; adapter fails closed until implemented.
        $confirmed = app(\App\Services\AxisVerificationService::class)->verify($orderId, $txn, (int) round($parsed['amount'] * 100), $order['resident_id']);
        abort_unless($confirmed, 503, 'Bank confirmation unavailable; do not pay again.');
        $db = DB::connection();
        $lock = 'hostel_public_upi_credit_v1';
        abort_unless((int) $db->selectOne('SELECT GET_LOCK(?, 10) AS acquired', [$lock])->acquired === 1, 503);
        try {
            $db->transaction(function () use ($orderId, $order, $parsed, $txn) {
                $resident = Resident::whereKey($order['resident_id'])->lockForUpdate()->firstOrFail();
                if ($this->isOrderAlreadyApplied($orderId)) return;
                abort_if(Payment::whereRaw("FIND_IN_SET(?, REPLACE(UPPER(COALESCE(transaction_id, '')), ' ', '')) > 0", [$txn])->exists(), 409, 'Reference already credited; reconcile with management.');
                abort_unless($resident->status === 'ACTIVE', 409, 'Resident requires reconciliation');
                $this->applyPaymentToLedger($resident, $orderId, (float) $parsed['amount'], $txn, $order['started_at']);
            }, 3);
        } finally {
            $db->selectOne('SELECT RELEASE_LOCK(?) AS released', [$lock]);
        }
        return $request->expectsJson() ? response()->json(['success' => true]) : redirect()->route('public.payment.success', ['order' => $orderId]);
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
            'return_url'     => url(config('services.axis.return_url', '/pay/axis/callback')),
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
        if (!config('services.axis.secret_key') || !isset($data['amount']) || !is_scalar($data['amount']) || !preg_match('/^\d{1,8}(?:\.\d{1,2})?$/D', (string) $data['amount'])) return null;
        foreach (['signature', 'order_id', 'txn_id', 'status'] as $key) {
            if (!isset($data[$key]) || !is_string($data[$key])) return null;
        }
        $received = $data['signature'];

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

        $stays = ResidentStay::with('rentHistories')->where('resident_id', $resident->id)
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
                ->sortByDesc(fn($stay) => $stay->join_date->format('Y-m-d') . '-' . str_pad((string) $stay->id, 20, '0', STR_PAD_LEFT))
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

        $cursor = Carbon::parse($stays->min('join_date') ?? $resident->joining_date)->startOfMonth();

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
                $monthRent = $stay->applicableRent($cursor);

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

            $rent = $currentStay->applicableRent($currentMonthStart);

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
                if ($payment->status === 'PAID') continue;
                $credit = min($credit, (float) $payment->balance_amount);
                if ($credit <= 0) {
                    continue;
                }

                $balance = max(0, (float) $payment->balance_amount - $credit);
                $cash    = (float) $payment->cash_paid_amount;
                $upi     = (float) $payment->upi_paid_amount + $credit;

                $refs = trim(($payment->transaction_id ?? '') . ',' . $gatewayTxnId, ',');
                abort_if(strlen($refs) > 255, 409, 'Reference storage limit; reconcile payment');
                $payment->update([
                    'upi_paid_amount' => $upi,
                    'balance_amount'  => $balance,
                    'payment_type'    => $cash > 0 ? 'both' : 'upi',
                    'transaction_id'  => $refs,
                    'status'          => $balance > 0 ? 'PARTIAL' : 'PAID',
                    'remark'          => trim(($payment->remark ? $payment->remark . ' | ' : '') . 'Online ' . $orderId . ' | INR ' . number_format($credit, 2, '.', '') . ' | ' . $gatewayTxnId),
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
                    'remark'           => 'Online ' . $orderId . ' | INR ' . number_format($credit, 2, '.', '') . ' | ' . $gatewayTxnId,
                    'status'           => $balance > 0 ? 'PARTIAL' : 'PAID',
                ]);
            }

            $remaining = round($remaining - $credit, 2);
            $credited  = true;
        }

        abort_if($remaining > 0 || !$credited, 409, 'Payment cannot be fully allocated; contact management for reconciliation. Do not pay again.');

        return $credited;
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
        $phone = preg_replace('/[\s()+-]/', '', $rawPhone);
        if (!preg_match('/^(?:91)?([6-9][0-9]{9})$/D', $phone, $m)) return null;
        $matches = Resident::with(['room', 'bed'])->where('hostel_id', $hostelId)
            ->where('status', 'ACTIVE')->whereRaw("REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(phone,' ',''),'-',''),'+',''),'(',''),')','') IN (?,?)", [$m[1], '91' . $m[1]])->limit(2)->get();
        return $matches->count() === 1 ? $matches->first() : null;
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
        abort_unless($hostel, 404);
        $data = $request->validate([
            'phone' => 'required|string|min:10|max:15',
            'amount' => 'required|numeric|min:1|max:99999999.99|decimal:0,2',
            'transaction_id' => 'required|string|regex:/^[A-Za-z0-9]{6,100}$/D',
            'payment_date' => 'required|date_format:Y-m-d|before_or_equal:today',
            'note' => 'nullable|string|max:255',
        ]);
        $resident = $this->findResident($hostel->id, $data['phone']);
        abort_unless($resident, 404);
        $utr = strtoupper($data['transaction_id']);
        $amount = (int) round($data['amount'] * 100);
        // No provider contract yet: fail closed, never trust a browser assertion.
        $verified = app(\App\Services\BankVerificationService::class)
            ->verify($hostel->id, $resident->id, $utr, $amount, $data['payment_date']);
        if (!$verified) {
            return response()->json(['success' => false, 'message' => 'Bank verification unavailable or not confirmed. No rent credit applied. Retry with the same reference; do not pay again.'], 503);
        }
        $db = DB::connection();
        // MySQL/MariaDB advisory lock serializes public UPI credits across residents.
        $lock = 'hostel_public_upi_credit_v1';
        if ((int) $db->selectOne('SELECT GET_LOCK(?, 10) AS acquired', [$lock])->acquired !== 1) {
            return response()->json(['success' => false, 'message' => 'Payment processing busy. Retry the same reference.'], 503);
        }
        try {
            $db->transaction(function () use ($resident, $hostel, $data, $utr, $amount) {
                $resident = Resident::whereKey($resident->id)->lockForUpdate()->firstOrFail();
                abort_unless($resident->hostel_id == $hostel->id && $resident->status === 'ACTIVE', 422);
                $duplicate = Payment::whereRaw("FIND_IN_SET(?, REPLACE(UPPER(COALESCE(transaction_id, '')), ' ', '')) > 0", [$utr])->exists();
                if ($duplicate) abort(422, 'Reference already recorded. Do not pay again.');
                $dues = $this->calculateDues($resident, now());
                $remaining = $amount;
                foreach ($dues['allocations'] as $alloc) {
                    if ($remaining === 0) break;
                    $payment = Payment::where('resident_id', $resident->id)->where('month', $alloc['month'])->where('year', $alloc['year'])->lockForUpdate()->first();
                    if ($payment && $payment->status === 'PAID') continue;
                    $available = (int) round(($payment ? $payment->balance_amount : $alloc['amount']) * 100);
                    $credit = min($remaining, max(0, $available));
                    if (!$credit) continue;
                    $balance = ($available - $credit) / 100;
                    $refs = trim(($payment->transaction_id ?? '') . ',' . $utr, ',');
                    if (strlen($refs) > 255) abort(422, 'Reference storage limit reached. Contact management.');
                    $entry = $data['payment_date'] . ' | UPI | INR ' . number_format($credit / 100, 2, '.', '') . ' | ' . $utr . ' | Bank verified';
                    if (!empty($data['note'])) $entry .= ' | ' . str_replace(["\r", "\n"], ' ', $data['note']);
                    $remark = trim(($payment->remark ?? '') . "\n" . $entry);
                    if (strlen($remark) > 65000) abort(422, 'Remark storage limit reached. Contact management.');
                    $values = ['upi_paid_amount' => round((float)($payment->upi_paid_amount ?? 0) + $credit / 100, 2), 'balance_amount' => $balance, 'status' => $balance > 0 ? 'PARTIAL' : 'PAID', 'payment_type' => ($payment->cash_paid_amount ?? 0) > 0 ? 'both' : 'upi', 'transaction_id' => $refs, 'remark' => $remark, 'payment_date' => $data['payment_date']];
                    if ($payment) $payment->update($values);
                    else Payment::create($values + ['resident_id' => $resident->id, 'month' => $alloc['month'], 'year' => $alloc['year'], 'receipt_no' => 'RCPT-' . date('Ymd') . '-' . strtoupper(Str::random(12)), 'rent_amount' => $alloc['rent'], 'discount_amount' => $alloc['discount'], 'fine_amount' => $alloc['fine'], 'cash_paid_amount' => 0]);
                    $remaining -= $credit;
                }
                if ($remaining !== 0) abort(422, 'Amount exceeds outstanding rent or month already paid. No credit applied; contact management for reconciliation.');
            }, 3);
        } finally {
            $db->selectOne('SELECT RELEASE_LOCK(?) AS released', [$lock]);
        }
        return response()->json(['success' => true, 'message' => 'Bank verified and rent credited.']);
    }
}
