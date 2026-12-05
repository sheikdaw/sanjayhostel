<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Hostel;
use App\Models\Room;
use App\Models\Resident;
use App\Models\ResidentStay;
use App\Models\Payment;
use Barryvdh\DomPDF\Facade\Pdf;
use Maatwebsite\Excel\Facades\Excel;
use App\Exports\HostelFinancialReportExport;
use Illuminate\Http\Request;
use Carbon\Carbon;

class HostelFinancialReportController extends Controller
{
    /* =========================================================
     |  INDEX
     ========================================================= */
    public function index(Request $request)
    {
        $user = auth()->user();
        abort_unless($user, 403);

        $isAdmin = method_exists($user, 'isAdmin') ? $user->isAdmin() : false;
        $allowedIds = $isAdmin
            ? null
            : (is_array($user->hostel_ids ?? null)
                ? $user->hostel_ids
                : (array) ($user->hostel_ids ?? []));

        $hostelsQuery = Hostel::query()->orderBy('hostel_name');
        if (!$isAdmin) {
            $hostelsQuery->whereIn('id', $allowedIds ?: [0]);
        }
        $hostels = $hostelsQuery->get();

        $validated = $request->validate([
            'month'     => 'nullable|date_format:Y-m',
            'hostel_id' => 'nullable',
        ]);

        $month    = $validated['month'] ?? now()->format('Y-m');
        $hostelId = $validated['hostel_id'] ?? 'all';

        if ($hostelId !== 'all' && $hostelId !== null) {
            abort_unless(
                $hostels->contains('id', (int) $hostelId),
                403,
                'You do not have access to this hostel.'
            );
        }

        $report = $this->generateReport($month, $hostelId, $allowedIds);

        return view('admin.reports.hostel-financial', [
            'hostels'        => $hostels,
            'report'         => $report,
            'selectedMonth'  => $month,
            'selectedHostel' => $hostelId,
        ]);
    }

    /* =========================================================
     |  GENERATE REPORT (hostel → room → bed)
     ========================================================= */
    private function generateReport(
        string $month,
        $hostelId = 'all',
        ?array $allowedIds = null
    ): array {

        $date      = Carbon::createFromFormat('!Y-m', $month);
        $startDate = $date->copy()->startOfMonth()->toDateString();
        $endDate   = $date->copy()->endOfMonth()->toDateString();

        /*
        |------------------------------------------------------------------
        | 1. Fetch ACTIVE stays for the month
        |------------------------------------------------------------------
        */
        $staysQuery = ResidentStay::with(['resident'])
            ->whereDate('join_date', '<=', $endDate)
            ->where(function ($q) use ($startDate) {
                $q->whereNull('vacate_date')
                    ->orWhereDate('vacate_date', '>=', $startDate);
            })
            ->whereHas('resident', function ($q) use ($hostelId, $allowedIds) {
                if ($hostelId !== 'all') {
                    $q->where('hostel_id', $hostelId);
                }
                if ($allowedIds !== null) {
                    $q->whereIn('hostel_id', $allowedIds ?: [0]);
                }
            })
            ->orderByDesc('join_date')->orderByDesc('id');

        $stays = $staysQuery->get();

        // Map resident_id => stay (latest stay per resident)
        $residentStays = $stays->groupBy('resident_id')->map(function ($items) {
            return $items->first();
        });

        $residentIds = $residentStays->keys()->all();

        /*
        |------------------------------------------------------------------
        | 2. Payments for selected month
        |------------------------------------------------------------------
        */
        $paymentsQuery = Payment::query()
            ->where('month', $date->month)
            ->where('year', $date->year);

        if ($residentIds) {
            $paymentsQuery->whereIn('resident_id', $residentIds);
        } else {
            $paymentsQuery->whereRaw('1 = 0');
        }

        $payments = $paymentsQuery->get()->groupBy('resident_id');

        /*
        |------------------------------------------------------------------
        | 3. Map occupied beds (bed_id => resident)
        |------------------------------------------------------------------
        */
        $occupiedBedsMap = [];
        $reported = [];
        foreach ($residentStays as $stay) {
            $resident = $stay->resident;
            if ($resident && $resident->status === 'ACTIVE' && $resident->bed_id && !isset($occupiedBedsMap[$resident->bed_id])) {
                $occupiedBedsMap[$resident->bed_id] = $resident;
            }
        }

        /*
        |------------------------------------------------------------------
        | 4. Load ALL rooms with beds (scoped to hostel)
        |------------------------------------------------------------------
        */
        $roomsQuery = Room::with([
            'hostel',
            'beds' => function ($q) {
                $q->orderByRaw('CAST(bed_no AS UNSIGNED) ASC');
            }
        ])
            ->whereHas('hostel', function ($q) use ($hostelId, $allowedIds) {
                if ($hostelId !== 'all') {
                    $q->where('id', $hostelId);
                }
                if ($allowedIds !== null) {
                    $q->whereIn('id', $allowedIds ?: [0]);
                }
            })
            ->orderBy('hostel_id')
            ->orderByRaw('CAST(room_no AS UNSIGNED) ASC');

        $rooms = $roomsQuery->get();

        /*
        |------------------------------------------------------------------
        | 5. Build Structure
        |------------------------------------------------------------------
        */
        $hostelGroups = [];

        foreach ($rooms as $room) {
            $hostel = $room->hostel;
            if (!$hostel) continue;

            $hostelKey = $hostel->id;
            $roomKey   = $room->id;

            if (!isset($hostelGroups[$hostelKey])) {
                $hostelGroups[$hostelKey] = [
                    'hostel_id'   => $hostel->id,
                    'hostel_name' => $hostel->hostel_name,
                    'hostel_code' => $hostel->hostel_code,
                    'persons'     => 0,
                    'expected'    => 0,
                    'collected'   => 0,
                    'discount'    => 0,
                    'fine'        => 0,
                    'pending'     => 0,
                    'vacant_beds' => 0,
                    'rooms'       => [],
                ];
            }

            $roomData = [
                'room_id'     => $room->id,
                'room_no'     => $room->room_no,
                'persons'     => 0,
                'expected'    => 0,
                'collected'   => 0,
                'discount'    => 0,
                'fine'        => 0,
                'pending'     => 0,
                'vacant_beds' => 0,
                'beds'        => [],
            ];

            foreach ($room->beds as $bed) {
                // Check our custom map instead of using bed->resident
                $resident = $occupiedBedsMap[$bed->id] ?? null;
                if ($resident && (int)$resident->hostel_id !== (int)$hostelKey) $resident = null;

                $bedRow = [
                    'bed_no'        => $bed->bed_no,
                    'bed_type'      => $bed->bed_type,
                    'status'        => $resident ? 'OCCUPIED' : ($bed->status === 'BLOCKED' ? 'BLOCKED' : ($bed->status === 'OCCUPIED' ? 'OCCUPIED (CURRENT)' : 'VACANT')),

                    'name'          => $resident ? $resident->name : '—',

                    'employee_code' => $resident ? $resident->employee_code : '—',

                    'code'          => $resident ? $resident->resident_code : '—',

                    'expected'      => 0,
                    'collected'     => 0,
                    'discount'      => 0,
                    'fine'          => 0,
                    'pending'       => 0,
                    'utr_id'        => '—',
                    'resident_id'   => $resident ? $resident->id : null,
                ];

                if ($resident) {
                    $reported[$resident->id] = true;
                    $stay     = $residentStays->get($resident->id);
                    $expected = (float) ($stay->rent_amount ?? $resident->rent_amount ?? 0);

                    $residentPayments = $payments->get($resident->id, collect());

                    $collected = (float) $residentPayments->sum(
                        fn($p) => (float) $p->cash_paid_amount + (float) $p->upi_paid_amount
                    );
                    $discount = (float) $residentPayments->sum('discount_amount');
                    $fine     = (float) $residentPayments->sum('fine_amount');
                    $utrIds   = $residentPayments->pluck('transaction_id')->filter()->unique()->implode(', ');
                    $pending  = max(0, round($expected + $fine - $discount - $collected, 2));

                    $bedRow['expected']  = round($expected, 2);
                    $bedRow['collected'] = round($collected, 2);
                    $bedRow['discount']  = round($discount, 2);
                    $bedRow['fine']      = round($fine, 2);
                    $bedRow['pending']   = $pending;
                    $bedRow['utr_id']    = $utrIds ?: '—';

                    $roomData['persons']++;
                    $roomData['expected']  += $bedRow['expected'];
                    $roomData['collected'] += $bedRow['collected'];
                    $roomData['discount']  += $bedRow['discount'];
                    $roomData['fine']      += $bedRow['fine'];
                    $roomData['pending']   += $bedRow['pending'];
                } elseif ($bed->status === 'VACANT') {
                    $roomData['vacant_beds']++;
                }

                $roomData['beds'][] = $bedRow;
            }

            foreach (['expected', 'collected', 'discount', 'fine', 'pending'] as $f) {
                $roomData[$f] = round($roomData[$f], 2);
            }

            $hostelGroups[$hostelKey]['persons']     += $roomData['persons'];
            $hostelGroups[$hostelKey]['expected']    += $roomData['expected'];
            $hostelGroups[$hostelKey]['collected']   += $roomData['collected'];
            $hostelGroups[$hostelKey]['discount']    += $roomData['discount'];
            $hostelGroups[$hostelKey]['fine']        += $roomData['fine'];
            $hostelGroups[$hostelKey]['pending']     += $roomData['pending'];
            $hostelGroups[$hostelKey]['vacant_beds'] += $roomData['vacant_beds'];

            $hostelGroups[$hostelKey]['rooms'][$roomKey] = $roomData;
        }

        // Financial rows without a reliable current bed assignment must not disappear.
        $hostels = Hostel::whereIn('id', $residentStays->map(fn($stay) => $stay->resident->hostel_id)->unique())->get()->keyBy('id');
        foreach ($residentStays as $id => $stay) {
            if (isset($reported[$id])) continue;
            $r = $stay->resident; $h = $hostels->get($r->hostel_id);
            if (!$h) continue;
            $zero = ['persons'=>0,'expected'=>0,'collected'=>0,'discount'=>0,'fine'=>0,'pending'=>0,'vacant_beds'=>0];
            if (!isset($hostelGroups[$h->id])) $hostelGroups[$h->id] = $zero + ['hostel_id'=>$h->id,'hostel_name'=>$h->hostel_name,'hostel_code'=>$h->hostel_code,'rooms'=>[]];
            if (!isset($hostelGroups[$h->id]['rooms'][0])) $hostelGroups[$h->id]['rooms'][0] = $zero + ['room_id'=>0,'room_no'=>'Historical / unassigned','beds'=>[]];
            $rows = $payments->get($id, collect());
            $expected = (float)$stay->rent_amount;
            $collected = (float)$rows->sum('cash_paid_amount') + (float)$rows->sum('upi_paid_amount');
            $discount = (float)$rows->sum('discount_amount'); $fine = (float)$rows->sum('fine_amount');
            $values = ['persons'=>1,'expected'=>$expected,'collected'=>$collected,'discount'=>$discount,'fine'=>$fine,'pending'=>max(0,round($expected+$fine-$discount-$collected,2))];
            foreach ($values as $key=>$value) {
                $hostelGroups[$h->id][$key] += $value;
                $hostelGroups[$h->id]['rooms'][0][$key] += $value;
            }
            $hostelGroups[$h->id]['rooms'][0]['beds'][] = $values + ['bed_no'=>'—','bed_type'=>'—','status'=>'HISTORICAL','name'=>$r->name,'employee_code'=>$r->employee_code,'code'=>$r->resident_code,'resident_id'=>$id,'utr_id'=>$rows->pluck('transaction_id')->filter()->unique()->implode(', ') ?: '—'];
        }

        /*
        |------------------------------------------------------------------
        | 6. Sort + round hostel totals
        |------------------------------------------------------------------
        */
        ksort($hostelGroups);

        foreach ($hostelGroups as &$hostelGroup) {
            ksort($hostelGroup['rooms']);

            foreach (['expected', 'collected', 'discount', 'fine', 'pending'] as $f) {
                $hostelGroup[$f] = round($hostelGroup[$f], 2);
            }
        }
        unset($hostelGroup);

        /*
        |------------------------------------------------------------------
        | 7. Grand totals
        |------------------------------------------------------------------
        */
        $totals = [
            'persons'     => 0,
            'expected'    => 0,
            'collected'   => 0,
            'discount'    => 0,
            'fine'        => 0,
            'pending'     => 0,
            'vacant_beds' => 0,
        ];

        foreach ($hostelGroups as $group) {
            foreach ($totals as $key => $value) {
                $totals[$key] += $group[$key] ?? 0;
            }
        }

        foreach (['expected', 'collected', 'discount', 'fine', 'pending'] as $k) {
            $totals[$k] = round($totals[$k], 2);
        }

        return [
            'month'       => $date->format('F Y'),
            'month_value' => $month,
            'hostels'     => array_values($hostelGroups),
            'totals'      => $totals,
        ];
    }

    /* =========================================================
     |  PDF DOWNLOAD
     ========================================================= */
    public function pdf(Request $request)
    {
        $validated = $request->validate([
            'month'     => 'required|date_format:Y-m',
            'hostel_id' => 'nullable',
        ]);

        $user       = auth()->user();
        abort_unless($user, 403);
        $isAdmin    = method_exists($user, 'isAdmin') ? $user->isAdmin() : false;
        $allowedIds = $isAdmin
            ? null
            : (is_array($user->hostel_ids ?? null)
                ? $user->hostel_ids
                : (array) ($user->hostel_ids ?? []));
        $hostelId   = $request->input('hostel_id', 'all');

        if ($hostelId !== 'all') {
            abort_unless(
                Hostel::whereIn('id', $allowedIds ?? Hostel::pluck('id')->all())
                    ->whereKey($hostelId)
                    ->exists(),
                403
            );
        }

        $report = $this->generateReport($validated['month'], $hostelId, $allowedIds);

        $pdf = Pdf::loadView('admin.reports.hostel-financial-pdf', compact('report'))
            ->setPaper('a4', 'landscape');

        return $pdf->download('hostel-financial-' . $validated['month'] . '.pdf');
    }

    /* =========================================================
     |  EXCEL DOWNLOAD
     ========================================================= */
    public function excel(Request $request)
    {
        $validated = $request->validate([
            'month'     => 'required|date_format:Y-m',
            'hostel_id' => 'nullable',
        ]);

        $user       = auth()->user();
        abort_unless($user, 403);
        $isAdmin    = method_exists($user, 'isAdmin') ? $user->isAdmin() : false;
        $allowedIds = $isAdmin
            ? null
            : (is_array($user->hostel_ids ?? null)
                ? $user->hostel_ids
                : (array) ($user->hostel_ids ?? []));
        $hostelId   = $request->input('hostel_id', 'all');

        if ($hostelId !== 'all') {
            abort_unless(
                Hostel::whereIn('id', $allowedIds ?? Hostel::pluck('id')->all())
                    ->whereKey($hostelId)
                    ->exists(),
                403
            );
        }

        $report = $this->generateReport($validated['month'], $hostelId, $allowedIds);

        return Excel::download(
            new HostelFinancialReportExport($report),
            'hostel-financial-' . $validated['month'] . '.xlsx'
        );
    }
}
