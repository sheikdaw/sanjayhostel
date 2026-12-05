<?php

namespace App\Http\Controllers;

use App\Models\Hostel;
use App\Models\Room;
use App\Models\Bed;
use App\Models\Resident;
use App\Models\ResidentStay;
use App\Models\Payment;
use App\Models\RoomType;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;

class AdminController extends Controller
{
    public function dashboard()
    {
        $user = auth()->user();

        // Get hostels based on user role
        if ($user->role === 'admin') {
            $hostels = Hostel::where('status', 'ACTIVE')->get();
            $hostelIds = $hostels->pluck('id')->toArray();
        } else {
            $hostelIds = $user->hostel_ids ?? [];
            $hostels = Hostel::whereIn('id', $hostelIds)->where('status', 'ACTIVE')->get();
        }

        if (empty($hostelIds)) {
            $hostelIds = [0];
        }

        // ============================================================
        // STATISTICS
        // ============================================================

        $totalHostels = $hostels->count();
        $totalRooms = Room::whereIn('hostel_id', $hostelIds)->count();
        $totalBeds = Bed::whereHas('room', fn($q) => $q->whereIn('hostel_id', $hostelIds))->count();
        $totalResidents = Resident::whereIn('hostel_id', $hostelIds)->where('status', 'ACTIVE')->count();
        $totalVacated = Resident::whereIn('hostel_id', $hostelIds)->where('status', 'VACATED')->count();

        $occupiedBeds = Bed::whereHas('room', fn($q) => $q->whereIn('hostel_id', $hostelIds))
            ->where('status', 'OCCUPIED')->count();
        $vacantBeds = Bed::whereHas('room', fn($q) => $q->whereIn('hostel_id', $hostelIds))
            ->where('status', 'VACANT')->count();
        $blockedBeds = Bed::whereHas('room', fn($q) => $q->whereIn('hostel_id', $hostelIds))
            ->where('status', 'BLOCKED')->count();

        $occupancyRate = ($totalBeds - $blockedBeds) > 0 ? round(($occupiedBeds / ($totalBeds - $blockedBeds)) * 100, 1) : 0;

        // ============================================================
        // PAYMENT STATISTICS — CURRENT MONTH
        // (Uses the SAME logic as PaymentController@buildRows)
        // ============================================================

        $now = Carbon::now();
        $currentMonth = (int) $now->month;
        $currentYear  = (int) $now->year;
        $monthLabel   = Carbon::create($currentYear, $currentMonth, 1)->format('F Y');

        $activeResidents = Resident::whereIn('hostel_id', $hostelIds)->where('status', 'ACTIVE')->get();
        $residents = Resident::whereIn('hostel_id', $hostelIds)->get();
        $stays = ResidentStay::whereIn('resident_id', $residents->pluck('id'))
            ->orderByDesc('join_date')->orderByDesc('id')->get()->groupBy('resident_id');
        $payments = Payment::whereIn('resident_id', $residents->pluck('id'))
            ->get()->groupBy(fn($p) => $p->resident_id . ':' . sprintf('%04d-%02d', $p->year, $p->month));
        $summarize = function ($people, Carbon $month) use ($stays, $payments) {
            $result = ['rent'=>0,'collected'=>0,'pending'=>0,'paid'=>0,'partial'=>0,'unpaid'=>0,'records'=>0,'with_payments'=>0,'details'=>[]];
            foreach ($people as $resident) {
                $stay = $stays->get($resident->id, collect())->first(fn($s) =>
                    $s->join_date <= $month->copy()->endOfMonth() && (!$s->vacate_date || $s->vacate_date >= $month->copy()->startOfMonth()));
                if (!$stay) continue;
                $rows = $payments->get($resident->id . ':' . $month->format('Y-m'), collect());
                $rent = (float) $stay->rent_amount;
                $paid = (float) $rows->sum('cash_paid_amount') + (float) $rows->sum('upi_paid_amount');
                $balance = max(0, round($rent + $rows->sum('fine_amount') - $rows->sum('discount_amount') - $paid, 2));
                $status = $balance == 0 ? 'paid' : ($paid > 0 ? 'partial' : 'unpaid');
                $result[$status]++;
                $result['rent'] += $rent; $result['collected'] += $paid; $result['pending'] += $balance;
                $result['records'] += $rows->count(); $result['with_payments'] += (int) $rows->isNotEmpty();
                if ($balance > 0) $result['details'][] = ['resident'=>$resident->name,'rent'=>$rent,'balance'=>$balance,'status'=>strtoupper($status)];
            }
            return $result;
        };
        $summary = $summarize($residents, $now);
        $totalRentForActiveResidents = $totalRent = $summary['rent'];
        $totalCollected = $summary['collected'];
        $totalPending = $totalBalance = $totalPendingAlternative = $summary['pending'];
        $paidCount = $summary['paid']; $partialCount = $summary['partial']; $pendingCount = $summary['unpaid'];
        $totalPayments = $summary['records']; $pendingDetails = $summary['details'];
        $months = []; $collections = []; $balances = [];
        for ($i=5; $i>=0; $i--) {
            $month = $now->copy()->startOfMonth()->subMonths($i);
            $m = $summarize($residents, $month);
            $months[] = $month->format('M');
            $collections[] = round($m['collected']/100000, 2);
            $balances[] = round($m['pending']/100000, 2);
        }

        // ============================================================
        // RECENT TRANSACTIONS
        // ============================================================

        $recentPayments = Payment::with(['resident', 'resident.hostel'])
            ->whereHas('resident', fn($q) => $q->whereIn('hostel_id', $hostelIds))
            ->orderBy('created_at', 'desc')
            ->limit(10)
            ->get();

        $recentResidents = Resident::with(['hostel', 'room', 'bed'])
            ->whereIn('hostel_id', $hostelIds)
            ->orderBy('created_at', 'desc')
            ->limit(5)
            ->get();

        // ============================================================
        // HOSTEL WISE STATISTICS
        // ============================================================

        $hostelStats = [];
        foreach ($hostels as $hostel) {
            $residentCount = Resident::where('hostel_id', $hostel->id)->where('status', 'ACTIVE')->count();
            $roomCount = Room::where('hostel_id', $hostel->id)->count();
            $bedCount = Bed::whereHas('room', fn($q) => $q->where('hostel_id', $hostel->id))->count();
            $occupiedCount = Bed::whereHas('room', fn($q) => $q->where('hostel_id', $hostel->id))
                ->where('status', 'OCCUPIED')->count();

            $h = $summarize($residents->where('hostel_id', $hostel->id), $now);
            $hostelCollected = $h['collected']; $hostelPending = $h['pending'];
            $hostelPaidCount = $h['paid']; $hostelPendingCount = $h['unpaid']; $hostelPartialCount = $h['partial'];
            $hostelBlocked = Bed::whereHas('room', fn($q) => $q->where('hostel_id', $hostel->id))->where('status','BLOCKED')->count();
            $hostelStats[] = [
                'name'            => $hostel->hostel_name,
                'code'            => $hostel->hostel_code,
                'residents'       => $residentCount,
                'rooms'           => $roomCount,
                'beds'            => $bedCount,
                'occupied'        => $occupiedCount,
                'occupancy_rate'  => ($bedCount - $hostelBlocked) > 0 ? round(($occupiedCount / ($bedCount - $hostelBlocked)) * 100, 1) : 0,
                'collected'       => $hostelCollected,
                'pending'         => $hostelPending,
                'paid_count'      => $hostelPaidCount,
                'pending_count'   => $hostelPendingCount,
                'partial_count'   => $hostelPartialCount,
            ];
        }

        // ============================================================
        // ROOM TYPE / BED TYPE / STATUS DISTRIBUTION
        // ============================================================

        $roomTypeDistribution = RoomType::whereHas('hostel', fn($q) => $q->whereIn('id', $hostelIds))
            ->select('room_type_name', DB::raw('count(*) as total'))
            ->groupBy('room_type_name')
            ->get();

        $bedTypeDistribution = Bed::whereHas('room', fn($q) => $q->whereIn('hostel_id', $hostelIds))
            ->select('bed_type', DB::raw('count(*) as total'))
            ->groupBy('bed_type')
            ->get();

        $statusDistribution = Resident::whereIn('hostel_id', $hostelIds)
            ->select('status', DB::raw('count(*) as total'))
            ->groupBy('status')
            ->get();

        // ============================================================
        // CALCULATION SUMMARY
        // ============================================================

        $calculationSummary = [
            'month'                             => $monthLabel,
            'total_active_residents'            => $activeResidents->count(),
            'total_rent_for_active_residents'   => $totalRentForActiveResidents,
            'total_collected'                   => $totalCollected,
            'total_pending'                     => $totalPending,
            'total_pending_alternative'         => $totalPendingAlternative,
            'paid_count'                        => $paidCount,
            'pending_count'                     => $pendingCount,
            'partial_count'                     => $partialCount,
            'payment_count'                     => $totalPayments,
            'residents_with_payments'           => $summary['with_payments'],
            'pending_details'                   => $pendingDetails,
        ];

        $currentUser = auth()->user();

        return view('main.admin.dashboard', compact(
            'hostels',
            'totalHostels',
            'totalRooms',
            'totalBeds',
            'totalResidents',
            'totalVacated',
            'occupiedBeds',
            'vacantBeds',
            'blockedBeds',
            'occupancyRate',
            'totalPayments',
            'totalCollected',
            'totalPending',
            'totalBalance',
            'totalRent',
            'pendingCount',
            'partialCount',
            'paidCount',
            'months',
            'collections',
            'balances',
            'recentPayments',
            'recentResidents',
            'hostelStats',
            'roomTypeDistribution',
            'bedTypeDistribution',
            'statusDistribution',
            'currentUser',
            'calculationSummary'
        ));
    }
}
