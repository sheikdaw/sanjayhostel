<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void {
        if (DB::table('payments')->select('resident_id','month','year')->groupBy('resident_id','month','year')->havingRaw('COUNT(*) > 1')->first()) {
            throw new \RuntimeException('Duplicate monthly payments exist. Reconcile manually before migrating.');
        }
        Schema::table('payments', function (Blueprint $table) {
            $table->unique(['resident_id','month','year'], 'payments_resident_month_year_unique');
        });
    }
    public function down(): void {
        Schema::table('payments', function (Blueprint $table) {
            $table->dropUnique('payments_resident_month_year_unique');
        });
    }
};
