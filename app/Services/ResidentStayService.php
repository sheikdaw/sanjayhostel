<?php

namespace App\Services;

use App\Models\Resident;
use App\Models\ResidentStay;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class ResidentStayService
{
    public function createFirstStay(Resident $resident): ResidentStay
    {
        return DB::transaction(function () use ($resident) {

            $existing = ResidentStay::where('resident_id', $resident->id)
                ->lockForUpdate()
                ->exists();

            if ($existing) {
                throw new RuntimeException(
                    'Stay history already exists.'
                );
            }

            return ResidentStay::create([
                'resident_id' => $resident->id,
                'join_date' => Carbon::parse(
                    $resident->joining_date
                )->toDateString(),
                'vacate_date' => $resident->status === 'VACATED'
                    ? ($resident->vacate_date ?? now()->toDateString())
                    : null,
                'rent_amount' => $resident->rent_amount,
            ]);
        });
    }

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
                    'Active stay history not found.'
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

    public function createNewStay(
        Resident $resident,
        ?string $joinDate = null
    ): ResidentStay {

        return DB::transaction(function () use ($resident, $joinDate) {

            $activeStay = ResidentStay::where(
                'resident_id',
                $resident->id
            )
                ->whereNull('vacate_date')
                ->lockForUpdate()
                ->exists();

            if ($activeStay) {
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
            )
                ->lockForUpdate()
                ->latest('join_date')
                ->first();

            if ($previousStay) {

                if (!$previousStay->vacate_date) {
                    throw new RuntimeException(
                        'Previous stay is not closed.'
                    );
                }

                if (
                    Carbon::parse($date)->lte(
                        Carbon::parse($previousStay->vacate_date)
                    )
                ) {
                    throw new RuntimeException(
                        'Rejoining date must be after previous vacate date.'
                    );
                }
            }

            return ResidentStay::create([
                'resident_id' => $resident->id,
                'join_date' => $date,
                'vacate_date' => null,
                'rent_amount' => $resident->rent_amount,
            ]);
        });
    }

    public function monthRent(
        int $residentId,
        Carbon $month,
        float $fallbackRent = 0
    ): float {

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

        return ResidentStay::appliesToMonth(
            $residentId,
            $month
        );
    }
}
