<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ResidentRentHistory extends Model
{
    protected $fillable = ['resident_stay_id', 'rent_amount', 'effective_from'];
    protected $casts = ['rent_amount' => 'decimal:2', 'effective_from' => 'date'];
    public function stay()
    {
        return $this->belongsTo(ResidentStay::class, 'resident_stay_id');
    }
}
