@extends('layouts.office')
@section('title','Deposit Ledger')
@section('page_title','Deposit Ledger')
@section('content')
<div class="card p-3">
<a href="{{ route('admin.deposits.index') }}">Back to deposits</a>
<h4>{{ $resident->name }} — {{ $resident->resident_code }}</h4>
<p>Expected deposit: ₹{{ number_format($resident->deposit_amount,2) }} | Status: {{ $resident->status }}</p>
@if($initialized)
<h5>Verified ledger balance: ₹{{ number_format($balance,2) }}</h5>
<p>Shortfall against expected deposit: ₹{{ number_format(max(0,$resident->deposit_amount-$balance),2) }}</p>
@else
<p class="alert alert-warning">Opening balance not verified. Check receipts and previous refunds before entering the actual deposit held. Enter zero if none is held.</p>
@endif
@if(session('success'))<div class="alert alert-success">{{ session('success') }}</div>@endif
@foreach($errors->all() as $error)<div class="alert alert-danger">{{ $error }}</div>@endforeach
@if($initialized || auth()->user()->isAdmin())
<form method="POST" action="{{ route('admin.deposits.store',$resident) }}" class="mb-4">
@csrf
<input type="hidden" name="request_id" value="{{ \Illuminate\Support\Str::uuid() }}">
<label>Transaction type</label><select name="type" class="form-select" required>
@if(!$initialized)<option value="OPENING">Verify opening balance</option>@else
@if($resident->status==='ACTIVE')<option value="COLLECTION">Collection</option>@endif
@if($resident->status==='VACATED')<option value="REFUND">Refund</option>@endif
<option value="DAMAGE">Damage deduction</option>
@endif
</select>
<label>Amount (₹)</label><input class="form-control" type="number" name="amount" min="0" max="99999999.99" step="0.01" required>
<label>Reason / receipt reference</label><textarea class="form-control" name="remarks" maxlength="500" required></textarea>
<button class="btn btn-primary mt-2" type="submit">Record transaction</button>
</form>
@endif
<div class="table-responsive"><table class="table"><thead><tr><th>Date</th><th>Type</th><th>Amount</th><th>Remarks</th><th>Recorded by</th></tr></thead><tbody>
@foreach($entries as $entry)<tr><td>{{ $entry->transaction_date->format('d-m-Y') }}</td><td>{{ $entry->type }}</td><td>₹{{ number_format($entry->amount,2) }}</td><td>{{ $entry->remarks }}</td><td>{{ $entry->creator?->name }}</td></tr>@endforeach
</tbody></table></div></div>
@endsection
