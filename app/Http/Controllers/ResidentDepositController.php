<?php
namespace App\Http\Controllers;
use App\Models\Resident;
use App\Models\ResidentDepositTransaction as Entry;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
class ResidentDepositController extends Controller {
    private function authorizeResident(Request $request, Resident $resident): void {
        $user = $request->user();
        abort_unless($user && $user->is_active && $user->canManageHostel($resident->hostel_id),403);
    }
    private function paise($amount): int { return (int) round((float) $amount * 100); }
    private function balance($entries): int {
        return $entries->sum(fn($e) => in_array($e->type,['OPENING','COLLECTION'],true) ? $this->paise($e->amount) : -$this->paise($e->amount));
    }
    public function index(Request $request) {
        $user = $request->user();
        abort_unless($user && $user->is_active && in_array($user->role,['admin','account'],true),403);
        $residents = Resident::query()->when(!$user->isAdmin(),fn($q)=>$q->whereIn('hostel_id',$user->hostel_ids ?? []))->orderBy('name')->paginate(50);
        return view('admin.deposits.index',compact('residents'));
    }
    public function show(Request $request, Resident $resident) {
        $this->authorizeResident($request,$resident);
        $entries = Entry::where('resident_id',$resident->id)->with('creator')->orderBy('id')->get();
        $initialized = $entries->contains('type','OPENING');
        $balance = $this->balance($entries)/100;
        return view('admin.deposits.show',compact('resident','entries','initialized','balance'));
    }
    public function store(Request $request, Resident $resident) {
        $this->authorizeResident($request,$resident);
        $data = $request->validate([
            'type'=>'required|in:OPENING,COLLECTION,REFUND,DAMAGE',
            'amount'=>'required|numeric|min:0|max:99999999.99|decimal:0,2',
            'remarks'=>'required|string|max:500',
            'request_id'=>'required|uuid',
        ]);
        DB::transaction(function () use ($request,$resident,$data) {
            $resident = Resident::whereKey($resident->id)->lockForUpdate()->firstOrFail();
            $this->authorizeResident($request,$resident);
            $entries = Entry::where('resident_id',$resident->id)->orderBy('id')->lockForUpdate()->get();
            if ($entries->contains('request_id',$data['request_id'])) return;
            $initialized = $entries->contains('type','OPENING');
            $amount = $this->paise($data['amount']);
            $balance = $this->balance($entries);
            $fail = fn($message) => throw ValidationException::withMessages(['amount'=>$message]);
            if ($data['type']==='OPENING') {
                abort_unless($request->user()->isAdmin(),403);
                if ($initialized || $entries->isNotEmpty()) $fail('Opening balance already verified.');
            } else {
                if (!$initialized) $fail('Verify opening balance first.');
                if ($amount<=0) $fail('Amount must be greater than zero.');
                if ($data['type']==='COLLECTION' && $resident->status!=='ACTIVE') $fail('Only active residents can receive new deposits.');
                if ($data['type']==='REFUND' && $resident->status!=='VACATED') $fail('Refund is allowed after vacating.');
                if (in_array($data['type'],['REFUND','DAMAGE'],true) && $amount>$balance) $fail('Amount exceeds available deposit.');
            }
            Entry::create([
                'resident_id'=>$resident->id,'hostel_id'=>$resident->hostel_id,'created_by'=>$request->user()->id,
                'type'=>$data['type'],'amount'=>number_format($amount/100,2,'.',''),
                'transaction_date'=>now()->toDateString(),'remarks'=>$data['remarks'],'request_id'=>$data['request_id'],
            ]);
        },3);
        return redirect()->route('admin.deposits.show',$resident)->with('success','Deposit transaction recorded.');
    }
}
