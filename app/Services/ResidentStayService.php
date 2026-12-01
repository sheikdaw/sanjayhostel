<?php

namespace App\Services;

use App\Models\Resident;
use App\Models\ResidentStay;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class ResidentStayService
{
    /**
     * Create the first stay when a resident is registered.
     */
    public function createFirstStay(Resident $resident): ResidentStay
    {
        return ResidentStay::create([
            'resident_id' => $resident->id,
            'join_date' => Carbon::parse($resident->joining_date)
                ->toDateString(),
            'vacate_date' => $resident->status === 'VACATED'
                ? ($resident->vacate_date ?? now()->toDateString())
                : null,
            'rent_amount' => $resident->rent_amount,
        ]);
    }

    /**
     * Close current stay.
     */
    public function closeStay(
        Resident $resident,
        ?string $vacateDate = null
    ): ResidentStay {
        return DB::transaction(function () use ($resident, $vacateDate) {

            $stay = ResidentStay::where('resident_id', $resident->id)
                ->whereNull('vacate_date')
                ->lockForUpdate()
                ->latest('join_date')
                ->first();

            if (!$stay) {
                throw new RuntimeException(
                    'No active stay history found for this resident.'
                );
            }

            $date = Carbon::parse(
                $vacateDate ?? now()
            )->toDateString();

            if (Carbon::parse($date)->lt($stay->join_date)) {
                throw new RuntimeException(
                    'Vacate date cannot be before joining date.'
                );
            }

            $stay->update([
                'vacate_date' => $date,
            ]);

            return $stay;
        });
    }

    /**
     * Create a new stay when resident rejoins.
     */
    public function createNewStay(
        Resident $resident,
        ?string $joinDate = null
    ): ResidentStay {
        return DB::transaction(function () use ($resident, $joinDate) {

            $existing = ResidentStay::where('resident_id', $resident->id)
                ->whereNull('vacate_date')
                ->lockForUpdate()
                ->exists();

            if ($existing) {
                throw new RuntimeException(
                    'Resident already has an active stay.'
                );
            }

            $date = Carbon::parse(
                $joinDate ?? now()
            )->toDateString();

            $previousStay = ResidentStay::where(
                'resident_id',
                $resident->id
            )->latest('join_date')->first();

            if (
                $previousStay &&
                Carbon::parse($date)->lte($previousStay->vacate_date)
            ) {
                throw new RuntimeException(
                    'Rejoining date must be after the previous vacate date.'
                );
            }

            return ResidentStay::create([
                'resident_id' => $resident->id,
                'join_date' => $date,
                'vacate_date' => null,
                'rent_amount' => $resident->rent_amount,
            ]);
        });
    }

    /**
     * Full month rent applies if resident stayed at least one day.
     */
    public function monthRent(
        int $residentId,
        Carbon $month,
        float $fallbackRent = 0
    ): float {
        if (!ResidentStay::appliesToMonth($residentId, $month)) {
            return 0;
        }

        return ResidentStay::rentForMonth(
            $residentId,
            $month,
            $fallbackRent
        );
    }

    public function occupiedDuringMonth(
        int $residentId,
        Carbon $month
    ): bool {
        return ResidentStay::appliesToMonth($residentId, $month);
    }
}
