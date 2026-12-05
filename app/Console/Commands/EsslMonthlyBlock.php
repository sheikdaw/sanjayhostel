<?php
namespace App\Console\Commands;

use App\Models\Resident;
use App\Models\Payment;
use Illuminate\Console\Command;

class EsslMonthlyBlock extends Command
{
    protected $signature = 'essl:sync-access {--hostel=} {--dry-run} {--force} {--limit=0}';
    protected $description = 'Report current rent dues and biometric registration issues without changing access';

    public function handle(): int
    {
        $now = now('Asia/Kolkata');
        $query = Resident::query()->where('status', 'ACTIVE')->orderBy('id');
        if ($this->option('hostel')) $query->where('hostel_id', $this->option('hostel'));
        $limit = max(0, (int) $this->option('limit'));
        $count = 0;
        $due = 0;
        foreach ($query->cursor() as $resident) {
            if ($limit && $count >= $limit) break;
            $count++;
            if ($resident->joining_date && $resident->joining_date->toDateString() > $now->toDateString()) continue;
            $payment = Payment::where('resident_id', $resident->id)
                ->where('month', $now->month)->where('year', $now->year)->first();
            $paid = $payment && $payment->status === 'PAID' && $payment->balance_amount !== null
                && (float) $payment->balance_amount <= 0;
            $state = $paid ? 'PAID' : ($now->day <= 10 ? 'GRACE' : 'OVERDUE - REMINDER');
            if (!$paid && $now->day > 10) $due++;
            $this->line("Resident {$resident->id}: {$state}" . (!$resident->employee_code ? ' | Missing employee code' : ''));
        }
        $this->info("Checked {$count}; overdue {$due}. No device commands sent.");
        return self::SUCCESS;
    }
}
