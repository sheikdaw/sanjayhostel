@extends('layouts.office')
@section('title','Resident Deposits')
@section('page_title','Resident Deposits')
@section('content')
<div class="card p-3">
<h4>Resident security deposits</h4>
<p>Existing deposit amount is the expected amount, not verified cash held.</p>
<div class="table-responsive"><table class="table"><thead><tr><th>Resident</th><th>Status</th><th>Expected deposit</th><th></th></tr></thead><tbody>
@foreach($residents as $resident)
<tr><td>{{ $resident->name }} ({{ $resident->resident_code }})</td><td>{{ $resident->status }}</td><td>₹{{ number_format($resident->deposit_amount,2) }}</td><td><a class="btn btn-sm btn-primary" href="{{ route('admin.deposits.show',$resident) }}">Manage</a></td></tr>
@endforeach
</tbody></table></div>{{ $residents->links() }}
</div>
@endsection
