<?php

namespace App\Http\Controllers;

use App\Models\Payment;
use App\Models\Resident;
use App\Models\ResidentStay;
use App\Models\Hostel;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Maatwebsite\Excel\Facades\Excel;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;

class BulkPaymentController extends Controller
{
    /**
     * Show the bulk upload page is not required.
     * The upload modal is included in the existing payments Blade page.
     */

    /**
     * STEP 1: Upload Excel and preview records.
     */
    public function preview(Request $request)
    {
        $request->validate([
            'month' => 'required|integer|min:1|max:12',
            'year' => 'required|integer|min:2020|max:2100',
            'excel_file' => 'required|file|mimes:xlsx,xls|max:10240',
        ]);

        try {
            // Remove a previous temporary upload from this session.
            $oldPath = session('bulk_payment_file');

            if ($oldPath && Storage::disk('local')->exists($oldPath)) {
                Storage::disk('local')->delete($oldPath);
            }

            $token = Str::uuid()->toString();
            $path = $request->file('excel_file')->storeAs(
                'bulk-payment-imports',
                $token . '.' . $request->file('excel_file')->getClientOriginalExtension(),
                'local'
            );

            session([
                'bulk_payment_file' => $path,
                'bulk_payment_token' => $token,
                'bulk_payment_month' => (int) $request->month,
                'bulk_payment_year' => (int) $request->year,
            ]);

            $rows = $this->readExcelRows($path);

            if (count($rows) > 1000) {
                Storage::disk('local')->delete($path);

                return response()->json([
                    'success' => false,
                    'message' => 'Maximum 1,000 rows are allowed per upload.',
                ], 422);
            }

            $validatedRows = $this->validateImportRows(
                $rows,
                (int) $request->month,
                (int) $request->year
            );

            $preview = [];

            foreach ($validatedRows as $item) {
                $preview[] = [
                    'row' => $item['row'],
                    'resident_id' => $item['resident_id'],
                    'resident_name' => $item['resident_name'],
                    'amount' => $item['amount'],
                    'transaction_type' => $item['transaction_type'],
                    'payment_date' => $item['payment_date'],
                    'status' => $item['status'],
                    'message' => $item['message'],
                ];
            }

            return response()->json([
                'success' => true,
                'token' => $token,
                'rows' => $preview,
                'summary' => [
                    'total' => count($preview),
                    'valid' => collect($preview)->where('status', 'VALID')->count(),
                    'skipped' => collect($preview)->where('status', 'SKIPPED')->count(),
                    'failed' => collect($preview)->where('status', 'FAILED')->count(),
                ],
            ]);

        } catch (\Throwable $e) {
            report($e);

            return response()->json([
                'success' => false,
                'message' => 'Unable to read the Excel file. Please check its format and headings.',
            ], 422);
        }
    }

    /**
     * STEP 2: Import the previously previewed file.
     */
    public function import(Request $request)
    {
        $request->validate([
            'token' => 'required|string',
        ]);

        $path = session('bulk_payment_file');

        if (
            !$path ||
            !hash_equals((string) session('bulk_payment_token'), (string) $request->token) ||
            !Storage::disk('local')->exists($path)
        ) {
            return response()->json([
                'success' => false,
                'message' => 'Upload session expired. Please upload the Excel file again.',
            ], 422);
        }

        $month = (int) session('bulk_payment_month');
        $year = (int) session('bulk_payment_year');

        try {
            $rows = $this->readExcelRows($path);

            $validatedRows = $this->validateImportRows($rows, $month, $year);

            $imported = 0;
            $skipped = 0;
            $failed = 0;
            $details = [];

            foreach ($validatedRows as $item) {
                if ($item['status'] === 'SKIPPED') {
                    $skipped++;

                    $details[] = [
                        'row' => $item['row'],
                        'resident_id' => $item['resident_id'],
                        'resident_name' => $item['resident_name'],
                        'status' => 'SKIPPED',
                        'message' => $item['message'],
                    ];

                    continue;
                }

                if ($item['status'] === 'FAILED') {
                    $failed++;

                    $details[] = [
                        'row' => $item['row'],
                        'resident_id' => $item['resident_id'],
                        'resident_name' => $item['resident_name'],
                        'status' => 'FAILED',
                        'message' => $item['message'],
                    ];

                    continue;
                }

                try {
                    $resident = $item['resident'];
                    $data = $item['data'];

                    $db = DB::connection();
                    $lock = 'hostel_public_upi_credit_v1';
                    if ((int) $db->selectOne('SELECT GET_LOCK(?, 10) AS acquired', [$lock])->acquired !== 1) {
                        throw new \RuntimeException('Payment system busy; retry later.');
                    }
                    try {
                        $db->transaction(function () use ($resident, $data, $month, $year) {
                            $fresh = Resident::whereKey($resident->id)->lockForUpdate()->firstOrFail();
                            if (!auth()->user()->hasAccessToHostel($fresh->hostel_id)) {
                                throw new \RuntimeException('Hostel access denied.');
                            }
                            $payment = Payment::where('resident_id', $fresh->id)->where('month', $month)
                                ->where('year', $year)->lockForUpdate()->first();
                            $values = $this->creditValues($fresh, $payment, $data, $month, $year);
                            if ($payment) {
                                $payment->update($values);
                            } else {
                                Payment::create($values + [
                                    'resident_id' => $fresh->id, 'month' => $month, 'year' => $year,
                                    'receipt_no' => 'RCPT-' . now()->format('Ymd') . '-' . strtoupper(Str::random(12)),
                                ]);
                            }
                        });
                    } finally {
                        $db->selectOne('SELECT RELEASE_LOCK(?) AS released', [$lock]);
                    }
                    // Do not report a committed payment as failed if device sync fails.
                    try {
                        app(PaymentController::class)->syncAccessForBulkImport($resident);
                    } catch (\Throwable $syncError) {
                        report($syncError);
                    }

                    $imported++;

                    $details[] = [
                        'row' => $item['row'],
                        'resident_id' => $resident->id,
                        'resident_name' => $resident->name,
                        'status' => 'IMPORTED',
                        'message' => 'Payment imported successfully.',
                    ];

                } catch (\RuntimeException $e) {
                    $skipped++;

                    $details[] = [
                        'row' => $item['row'],
                        'resident_id' => $item['resident_id'],
                        'resident_name' => $item['resident_name'],
                        'status' => 'SKIPPED',
                        'message' => $e->getMessage(),
                    ];

                } catch (\Throwable $e) {
                    report($e);
                    $failed++;

                    $details[] = [
                        'row' => $item['row'],
                        'resident_id' => $item['resident_id'],
                        'resident_name' => $item['resident_name'],
                        'status' => 'FAILED',
                        'message' => 'Import failed. Check server logs before retrying.',
                    ];
                }
            }

            Storage::disk('local')->delete($path);

            session()->forget([
                'bulk_payment_file',
                'bulk_payment_token',
                'bulk_payment_month',
                'bulk_payment_year',
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Bulk payment import completed.',
                'summary' => [
                    'total' => count($validatedRows),
                    'imported' => $imported,
                    'skipped' => $skipped,
                    'failed' => $failed,
                ],
                'details' => $details,
            ]);

        } catch (\Throwable $e) {
            report($e);

            return response()->json([
                'success' => false,
                'message' => 'Import failed. Please try uploading the file again.',
            ], 500);
        }
    }

    /**
     * Read Excel rows using the first row as column headings.
     */
    private function readExcelRows(string $path): array
    {
        $fullPath = Storage::disk('local')->path($path);
        $sheets = Excel::toArray([], $fullPath);

        if (empty($sheets) || empty($sheets[0])) {
            throw new \RuntimeException('The Excel sheet is empty.');
        }

        $sheet = $sheets[0];

        $headers = array_map(function ($header) {
            return strtolower(trim(str_replace('_', ' ', (string) $header)));
        }, array_shift($sheet));

        $required = [
            'date',
            'resident id',
            'amount',
            'fine',
            'discount',
            'transaction type',
        ];

        foreach ($required as $heading) {
            if (!in_array($heading, $headers, true)) {
                throw new \RuntimeException("Missing Excel column: {$heading}");
            }
        }

        $rows = [];

        foreach ($sheet as $index => $values) {
            if (collect($values)->filter(fn($value) => $value !== null && $value !== '')->isEmpty()) {
                continue;
            }

            $row = [];

            foreach ($headers as $columnIndex => $header) {
                $row[$header] = $values[$columnIndex] ?? null;
            }

            $row['_excel_row'] = $index + 2;
            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * Validate all rows and identify duplicates.
     */
    private function validateImportRows(array $rows, int $month, int $year): array
    {
        $results = [];
        $seenResidentIds = [];

        foreach ($rows as $row) {
            $excelRow = $row['_excel_row'];
            $residentId = trim((string) ($row['resident id'] ?? ''));

            $result = [
                'row' => $excelRow,
                'resident_id' => $residentId,
                'resident_name' => 'Unknown',
                'amount' => $row['amount'] ?? 0,
                'transaction_type' => strtolower(trim((string) ($row['transaction type'] ?? ''))),
                'payment_date' => null,
                'status' => 'FAILED',
                'message' => '',
                'resident' => null,
                'data' => [],
            ];

            if ($residentId === '' || !ctype_digit($residentId)) {
                $result['message'] = 'Resident ID must be a valid numeric database ID.';
                $results[] = $result;
                continue;
            }

            if (isset($seenResidentIds[$residentId])) {
                $result['status'] = 'SKIPPED';
                $result['message'] = 'Duplicate Resident ID in this Excel file.';
                $results[] = $result;
                continue;
            }

            $seenResidentIds[$residentId] = true;

            $resident = Resident::find((int) $residentId);

            if (!$resident) {
                $result['message'] = 'Resident ID not found.';
                $results[] = $result;
                continue;
            }

            $result['resident'] = $resident;
            $result['resident_name'] = $resident->name;

            if (!auth()->user()->hasAccessToHostel($resident->hostel_id)) {
                $result['message'] = 'You do not have access to this resident’s hostel.';
                $results[] = $result;
                continue;
            }

            $transactionType = strtolower(trim((string) ($row['transaction type'] ?? '')));
            if (!in_array($transactionType, ['cash', 'upi'], true)) {
                $result['message'] = 'Transaction Type must be Cash or UPI.';
                $results[] = $result;
                continue;
            }

            if (!is_numeric($row['amount'] ?? null) || (float) $row['amount'] <= 0) {
                $result['message'] = 'Amount must be a valid positive number.';
                $results[] = $result;
                continue;
            }

            $fine = $row['fine'] ?? 0;
            $discount = $row['discount'] ?? 0;

            if (!is_numeric($fine) || (float) $fine < 0) {
                $result['message'] = 'Fine must be a valid non-negative number.';
                $results[] = $result;
                continue;
            }

            if (!is_numeric($discount) || (float) $discount < 0) {
                $result['message'] = 'Discount must be a valid non-negative number.';
                $results[] = $result;
                continue;
            }

            try {
                $rawDate = $row['date'] ?? null;
                if ($rawDate === null || trim((string) $rawDate) === '') { throw new \RuntimeException('Missing date'); }

                if (is_numeric($rawDate)) {
                    $paymentDate = Carbon::instance(
                        ExcelDate::excelToDateTimeObject((float) $rawDate)
                    );
                } else {
                    $paymentDate = Carbon::parse($rawDate);
                }

                if ($paymentDate->isAfter(now()->endOfDay())) {
                    $result['message'] = 'Payment date cannot be in the future.';
                    $results[] = $result;
                    continue;
                }

            } catch (\Throwable $e) {
                $result['message'] = 'Invalid payment date.';
                $results[] = $result;
                continue;
            }

            $result['payment_date'] = $paymentDate->format('Y-m-d');
            $result['amount'] = (float) $row['amount'];
            $result['transaction_type'] = $transactionType;
            $result['status'] = 'VALID';
            $result['message'] = 'Ready to import.';

            $result['data'] = [
                'payment_date' => $paymentDate->format('Y-m-d'),
                'amount' => (float) $row['amount'],
                'fine' => (float) $fine,
                'discount' => (float) $discount,
                'transaction_type' => $transactionType,
                'transaction_id' => trim((string) ($row['transaction id'] ?? '')) ?: null,
                'remark' => trim((string) ($row['remark'] ?? '')) ?: 'Bulk payment import',
            ];

            try {
                $payment = Payment::where('resident_id', $resident->id)->where('month', $month)->where('year', $year)->first();
                $this->creditValues($resident, $payment, $result['data'], $month, $year);
            } catch (\RuntimeException $e) {
                $result['status'] = 'SKIPPED';
                $result['message'] = $e->getMessage();
            }
            $results[] = $result;
        }

        return $results;
    }

    private function creditValues(Resident $resident, ?Payment $payment, array $data, int $month, int $year): array
    {
        $start = Carbon::create($year, $month, 1)->startOfMonth();
        $end = $start->copy()->endOfMonth();
        if (!$payment && !ResidentStay::where('resident_id', $resident->id)
            ->whereDate('join_date', '<=', $end->toDateString())
            ->where(fn($q) => $q->whereNull('vacate_date')->orWhereDate('vacate_date', '>=', $start->toDateString()))->exists()) {
            throw new \RuntimeException('No stay in selected rent month.');
        }
        $paise = static fn($v) => (int) round((float) $v * 100);
        foreach (['amount', 'fine', 'discount'] as $key) {
            $v = (float) $data[$key];
            if (!is_finite($v) || $v < 0 || $v > 99999999 || abs($v * 100 - round($v * 100)) > 0.00001) {
                throw new \RuntimeException('Invalid monetary precision or amount.');
            }
        }
        $rent = $paise($payment ? $payment->rent_amount : ResidentStay::rentForMonth($resident->id, $start));
        $fine = $paise($payment ? $payment->fine_amount : $data['fine']);
        $discount = $paise($payment ? $payment->discount_amount : ($data['discount'] > 0 ? $data['discount'] : $this->getDateBasedDiscount(Carbon::parse($data['payment_date']))));
        if ($payment && (($data['fine'] > 0 && $paise($data['fine']) !== $fine) || ($data['discount'] > 0 && $paise($data['discount']) !== $discount))) {
            throw new \RuntimeException('Existing fine/discount differs; reconcile separately.');
        }
        $cash = $paise($payment->cash_paid_amount ?? 0);
        $upi = $paise($payment->upi_paid_amount ?? 0);
        $due = $rent + $fine - $discount - $cash - $upi;
        $amount = $paise($data['amount']);
        if ($due <= 0 || strtoupper((string) ($payment->status ?? '')) === 'PAID') throw new \RuntimeException('Month already paid.');
        if ($amount <= 0 || $amount > $due) throw new \RuntimeException('Amount exceeds balance or is invalid.');
        $ref = strtoupper(trim((string) $data['transaction_id']));
        // Require a unique receipt reference for cash too, to prevent repeated imports.
        if (!preg_match('/^[A-Z0-9-]{6,100}$/D', $ref)) throw new \RuntimeException('Enter a unique UTR or cash receipt reference (6–100 characters).');
        if (Payment::whereRaw("FIND_IN_SET(?, REPLACE(UPPER(COALESCE(transaction_id, '')), ' ', '')) > 0", [$ref])->exists()) throw new \RuntimeException('Transaction reference already used.');
        $refs = trim(($payment->transaction_id ?? '') . ',' . $ref, ',');
        if (strlen($refs) > 255) throw new \RuntimeException('Transaction reference column limit reached.');
        if ($data['transaction_type'] === 'cash') $cash += $amount; else $upi += $amount;
        $remark = trim(($payment->remark ?? '') . "\n" . $data['payment_date'] . ' | ' . strtoupper($data['transaction_type']) . ' | INR ' . number_format($amount / 100, 2, '.', '') . ' | ' . $ref . ' | Admin bulk import | ' . $data['remark']);
        return ['rent_amount'=>$rent/100, 'fine_amount'=>$fine/100, 'discount_amount'=>$discount/100,
            'cash_paid_amount'=>$cash/100, 'upi_paid_amount'=>$upi/100, 'balance_amount'=>($due-$amount)/100,
            'status'=>$due === $amount ? 'PAID' : 'PARTIAL', 'payment_type'=>$cash && $upi ? 'both' : ($cash ? 'cash' : 'upi'),
            'transaction_id'=>$refs, 'remark'=>$remark, 'payment_date'=>$data['payment_date']];
    }

    /**
     * Same date-discount rules as the existing PaymentController.
     */
    private function getDateBasedDiscount(Carbon $date): float
    {
        if (!$date->isSameMonth(now())) {
            return 0;
        }

        if ($date->day >= 1 && $date->day <= 5) {
            return 250;
        }

        if ($date->day >= 6 && $date->day <= 10) {
            return 125;
        }

        return 0;
    }
}
