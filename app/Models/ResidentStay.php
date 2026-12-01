<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Carbon\Carbon;

class ResidentStay extends Model
{
    protected $fillable = [
        'resident_id',
        'join_date',
        'vacate_date',
        'rent_amount',
    ];

    protected $casts = [
        'join_date' => 'date',
        'vacate_date' => 'date',
        'rent_amount' => 'decimal:2',
    ];

    public function resident()
    {
        return $this->belongsTo(Resident::class);
    }

    /**
     * Is the resident eligible for rent in this calendar month?
     * Any one day of occupancy means full month rent.
     */
    public static function appliesToMonth(
        int $residentId,
        Carbon $month
    ): bool {
        $start = $month->copy()->startOfMonth()->toDateString();
        $end = $month->copy()->endOfMonth()->toDateString();

        return self::where('resident_id', $residentId)
            ->whereDate('join_date', '<=', $end)
            ->where(function ($q) use ($start) {
                $q->whereNull('vacate_date')
                    ->orWhereDate('vacate_date', '>=', $start);
            })
            ->exists();
    }

    /**
     * Rent snapshot for the month.
     */
    public static function rentForMonth(
        int $residentId,
        Carbon $month,
        float $fallback = 0
    ): float {
        $start = $month->copy()->startOfMonth()->toDateString();
        $end = $month->copy()->endOfMonth()->toDateString();

        $stay = self::where('resident_id', $residentId)
            ->whereDate('join_date', '<=', $end)
            ->where(function ($q) use ($start) {
                $q->whereNull('vacate_date')
                    ->orWhereDate('vacate_date', '>=', $start);
            })
            ->orderByDesc('join_date')
            ->first();

        return $stay ? (float) $stay->rent_amount : $fallback;
    }
}
