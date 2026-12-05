<?php
namespace App\Http\Middleware;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
class PaymentWriteLock
{
    public function handle(Request $request, Closure $next)
    {
        $db = DB::connection();
        $lock = 'hostel_public_upi_credit_v1';
        if ((int) $db->selectOne('SELECT GET_LOCK(?, 10) AS acquired', [$lock], false)->acquired !== 1) {
            return response()->json(['success'=>false,'message'=>'Payment processing busy. Refresh before retrying.'], 503);
        }
        try { return $next($request); }
        finally { $db->selectOne('SELECT RELEASE_LOCK(?) AS released', [$lock], false); }
    }
}
