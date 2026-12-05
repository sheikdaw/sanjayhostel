<?php
namespace App\Console\Commands;
use App\Models\Resident;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
class ProfileSetupCode extends Command
{
    protected $signature = 'profile:setup-code {resident_id}';
    protected $description = 'Issue a one-time email enrollment code for an active resident';
    public function handle(): int
    {
        $r = Resident::whereKey($this->argument('resident_id'))->where('status','ACTIVE')->first();
        if (!$r || trim((string)$r->email) !== '') { $this->error('Active resident without email required.'); return 1; }
        $code = bin2hex(random_bytes(8));
        $key = 'profile-enroll:'.$r->id;
        Cache::lock($key.':lock',10)->block(5,function() use($key,$code){ Cache::put($key,hash_hmac('sha256',$code,config('app.key')),now()->addMinutes(15)); });
        $this->info('Setup code: '.$code.' (valid 15 minutes; one use). Share privately after checking identity.');
        return 0;
    }
}
