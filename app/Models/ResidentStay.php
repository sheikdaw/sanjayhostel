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
     * Check whether a resident stayed at least one day
     * during the selected calendar month.
     */
    public static function appliesToMonth(
        int $residentId,
        Carbon $month
    ): bool {
        $start = $month->copy()->startOfMonth()->toDateString();
        $end = $month->copy()->endOfMonth()->toDateString();

        return self::where('resident_id', $residentId)
            ->whereDate('join_date', '<=', $end)
            ->where(function ($query) use ($start) {
                $query->whereNull('vacate_date')
                    ->orWhereDate('vacate_date', '>=', $start);
            })
            ->exists();
    }

    /**
     * Get rent for the latest stay overlapping the month.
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
            ->where(function ($query) use ($start) {
                $query->whereNull('vacate_date')
                    ->orWhereDate('vacate_date', '>=', $start);
            })
            ->orderByDesc('join_date')
            ->orderByDesc('id')
            ->first();

        return $stay
            ? (float) $stay->rent_amount
            : 0.0;
    }
}
