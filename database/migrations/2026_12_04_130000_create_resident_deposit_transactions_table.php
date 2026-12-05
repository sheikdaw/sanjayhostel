<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void {
        Schema::create('resident_deposit_transactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('resident_id')->constrained()->restrictOnDelete();
            $table->foreignId('hostel_id')->constrained()->restrictOnDelete();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->string('type', 20);
            $table->decimal('amount', 10, 2);
            $table->date('transaction_date');
            $table->string('remarks', 500);
            $table->uuid('request_id')->unique();
            $table->timestamps();
            $table->index(['resident_id', 'type']);
        });
    }
    public function down(): void {
        if (\Illuminate\Support\Facades\DB::table('resident_deposit_transactions')->exists()) {
            throw new \RuntimeException('Deposit history exists; export and reconcile before rollback.');
        }
        Schema::dropIfExists('resident_deposit_transactions');
    }
};
