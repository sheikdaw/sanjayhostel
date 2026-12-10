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

            $resident = Resident::whereKey($resident->id)->lockForUpdate()->firstOrFail();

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

            $resident = Resident::whereKey($resident->id)->lockForUpdate()->firstOrFail();

            $stay = ResidentStay::where('resident_id', $resident->id)
                ->whereNull('vacate_date')
                ->lockForUpdate()
                ->latest('join_date')->orderByDesc('id')
                ->first();

            if (!$stay) {
                throw new RuntimeException(
                    'Active stay history not found.'
                );
            }

            $date = Carbon::parse(
                $vacateDate ?? now()
            )->toDateString();

            if (Carbon::parse($date)->isFuture() && $date !== now()->toDateString()) {
                throw new RuntimeException('Future vacate date is not allowed.');
            }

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

            $resident = Resident::whereKey($resident->id)->lockForUpdate()->firstOrFail();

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

            if ($date > now()->toDateString()) {
                throw new RuntimeException('Future rejoining date is not allowed.');
            }

            $previousStay = ResidentStay::where(
                'resident_id',
                $resident->id
            )
                ->lockForUpdate()
                ->latest('join_date')->orderByDesc('id')
                ->first();

            if ($previousStay) {

                if (!$previousStay->vacate_date) {
                    throw new RuntimeException(
                        'Previous stay is not closed.'
                    );
                }

                if (
                    Carbon::parse($date)->lt(
                        Carbon::parse($previousStay->vacate_date)
                    )
                ) {
                    throw new RuntimeException(
                        'Rejoining date cannot be before previous vacate date.'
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
    public function updateMonthlyRent(
    Resident $resident,
    float $newRent
): void {

    DB::transaction(function () use ($resident, $newRent) {

        $resident = Resident::whereKey($resident->id)
            ->lockForUpdate()
            ->firstOrFail();

        $newRent = round($newRent, 2);

        if (
            !is_finite($newRent) ||
            $newRent < 0 ||
            $newRent > 99999999.99
        ) {
            throw new RuntimeException(
                'Invalid monthly rent amount.'
            );
        }

        $oldRent = round(
            (float) $resident->rent_amount,
            2
        );

        // No change required.
        if ($oldRent === $newRent) {
            return;
        }

        // Only active residents can update rent.
        if ($resident->status !== 'ACTIVE') {
            throw new RuntimeException(
                'Monthly rent can only be updated for active residents.'
            );
        }

        // Find current active stay.
        $stays = ResidentStay::where(
                'resident_id',
                $resident->id
            )
            ->whereNull('vacate_date')
            ->lockForUpdate()
            ->get();

        if ($stays->count() !== 1) {
            throw new RuntimeException(
                'Invalid active stay history.'
            );
        }

        $stay = $stays->first();

        // New rent applicable from current month.
        $effectiveMonth = Carbon::now(
                config('app.timezone', 'Asia/Kolkata')
            )
            ->startOfMonth()
            ->toDateString();

        // Save historical rent change.
        $stay->rentHistories()->updateOrCreate(
            [
                'effective_from' => $effectiveMonth,
            ],
            [
                'rent_amount' => $newRent,
            ]
        );

        // Update current resident rent.
        $resident->update([
            'rent_amount' => $newRent,
        ]);
    });
}
}
