<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
class ResidentDepositTransaction extends Model {
    protected $fillable = ['resident_id','hostel_id','created_by','type','amount','transaction_date','remarks','request_id'];
    protected $casts = ['amount'=>'decimal:2','transaction_date'=>'date'];
    public function resident() { return $this->belongsTo(Resident::class); }
    public function creator() { return $this->belongsTo(User::class,'created_by'); }
}
