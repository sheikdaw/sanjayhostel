<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void {
        Schema::create('resident_rent_histories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('resident_stay_id')->constrained('resident_stays')->cascadeOnDelete();
            $table->decimal('rent_amount',10,2);
            $table->date('effective_from');
            $table->timestamps();
            $table->unique(['resident_stay_id','effective_from'],'resident_stay_rent_month_unique');
        });
    }
    public function down(): void { Schema::dropIfExists('resident_rent_histories'); }
};
