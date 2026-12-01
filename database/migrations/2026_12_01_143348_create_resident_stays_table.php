<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('resident_stays', function (Blueprint $table) {
            $table->id();

            $table->foreignId('resident_id')
                ->constrained('residents')
                ->cascadeOnDelete();

            $table->date('join_date');
            $table->date('vacate_date')->nullable();

            // Rent applicable during this stay
            $table->decimal('rent_amount', 10, 2)->default(0);

            $table->timestamps();

            $table->index(['resident_id', 'join_date', 'vacate_date']);
        });

        // Backfill one known stay for each existing resident.
        // Old erased rejoin/vacate gaps cannot be reconstructed automatically.
        DB::table('residents')
            ->orderBy('id')
            ->chunkById(500, function ($residents) {
                foreach ($residents as $resident) {
                    if (!$resident->joining_date) {
                        continue;
                    }

                    $vacateDate = null;

                    if (strtoupper($resident->status) === 'VACATED') {
                        $vacateDate = $resident->vacate_date
                            ?: ($resident->updated_at
                                ? date('Y-m-d', strtotime($resident->updated_at))
                                : date('Y-m-d'));
                    }

                    DB::table('resident_stays')->insert([
                        'resident_id' => $resident->id,
                        'join_date' => $resident->joining_date,
                        'vacate_date' => $vacateDate,
                        'rent_amount' => $resident->rent_amount ?? 0,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }
            });
    }

    public function down(): void
    {
        Schema::dropIfExists('resident_stays');
    }
};
