<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Carbon\Carbon;

class ResidentStay extends Model
{
    protected $fillable = ['resident_id', 'join_date', 'vacate_date', 'rent_amount'];
    protected $casts = ['join_date' => 'date', 'vacate_date' => 'date', 'rent_amount' => 'decimal:2'];
    public function resident()
    {
        return $this->belongsTo(Resident::class);
    }
    public function rentHistories()
    {
        return $this->hasMany(ResidentRentHistory::class);
    }
    public function applicableRent(Carbon $month): float
    {
        $start = $month->copy()->startOfMonth()->toDateString();
        $history = $this->relationLoaded('rentHistories')
            ? $this->rentHistories->filter(fn($h) => $h->effective_from->toDateString() <= $start)->sortByDesc(fn($h) => $h->effective_from->toDateString())->first()
            : $this->rentHistories()->whereDate('effective_from', '<=', $start)->orderByDesc('effective_from')->first();
        return (float) ($history ? $history->rent_amount : $this->rent_amount);
    }
    private static function monthQuery(int $residentId, Carbon $month)
    {
        $start = $month->copy()->startOfMonth()->toDateString();
        $end = $month->copy()->endOfMonth()->toDateString();
        return self::where('resident_id', $residentId)->whereDate('join_date', '<=', $end)
            ->where(fn($q) => $q->whereNull('vacate_date')->orWhereDate('vacate_date', '>=', $start));
    }
    public static function appliesToMonth(int $residentId, Carbon $month): bool
    {
        return self::monthQuery($residentId, $month)->exists();
    }

    public static function rentForMonth(int $residentId, Carbon $month, float $fallback = 0): float
    {
        $stay = self::monthQuery($residentId, $month)->with('rentHistories')->orderByDesc('join_date')->orderByDesc('id')->first();
        return $stay ? $stay->applicableRent($month) : 0.0;
    }
}
