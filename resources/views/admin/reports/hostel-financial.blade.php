@extends('layouts.office')

@section('content')

<style>
.report-wrapper {
    padding: 20px;
    background: #f5f7fb;
    min-height: 100vh;
}

.report-card {
    background: #fff;
    border: 1px solid #e5e7eb;
    border-radius: 12px;
    padding: 20px;
    margin-bottom: 20px;
}

.report-stat {
    border: 1px solid #e5e7eb;
    border-radius: 12px;
    padding: 18px;
    height: 100%;
    background: #fff;
}

.report-stat h3 {
    font-size: 24px;
    font-weight: 700;
    margin: 8px 0 0;
}

.report-stat small {
    color: #64748b;
}

.table thead th {
    background: #f1f5f9;
    white-space: nowrap;
    font-size: 12px;
    text-transform: uppercase;
}

.table td {
    vertical-align: middle;
}

.hostel-heading {
    background: #eaf1ff;
    font-weight: 700;
}

.room-heading {
    background: #f8fafc;
    font-weight: 600;
}

.money {
    text-align: right;
    white-space: nowrap;
}

.vacant-badge {
    display: inline-block;
    min-width: 26px;
    padding: 2px 8px;
    border-radius: 999px;
    background: #fef3c7;
    color: #92400e;
    font-weight: 700;
    font-size: 12px;
}

.vacant-badge.zero {
    background: #e5e7eb;
    color: #6b7280;
}

@media(max-width:768px) {
    .report-wrapper {
        padding: 10px;
    }

    .report-card {
        padding: 12px;
    }
}
</style>

<div class="report-wrapper">

    <div class="d-flex flex-wrap justify-content-between
                align-items-center gap-3 mb-4">

        <div>
            <h3 class="fw-bold mb-1">
                <i class="bi bi-bar-chart-line"></i>
                Financial Report
            </h3>

            <div class="text-muted">
                Hostel-wise & Room-wise Monthly Collection
            </div>
        </div>

        <div class="d-flex gap-2 flex-wrap">

            <a href="{{ route('admin.hostel-financial.pdf', request()->query()) }}"
               class="btn btn-danger">
                <i class="bi bi-file-pdf"></i> PDF
            </a>

            <a href="{{ route('admin.hostel-financial.excel', request()->query()) }}"
               class="btn btn-success">
                <i class="bi bi-file-earmark-excel"></i> Excel
            </a>

        </div>
    </div>

    {{-- FILTER --}}

    <div class="report-card">

        <form method="GET"
              action="{{ route('admin.hostel-financial.index') }}">

            <div class="row g-3 align-items-end">

                <div class="col-md-4">

                    <label class="form-label fw-semibold">
                        Select Month
                    </label>

                    <input type="month"
                           name="month"
                           class="form-control"
                           value="{{ $selectedMonth }}"
                           required>
                </div>

                <div class="col-md-5">

                    <label class="form-label fw-semibold">
                        Select Hostel
                    </label>

                    <select name="hostel_id" class="form-select">

                        <option value="all"
                            {{ $selectedHostel == 'all' ? 'selected' : '' }}>
                            All Hostels
                        </option>

                        @foreach($hostels as $hostel)

                            <option value="{{ $hostel->id }}"
                                {{ (string)$selectedHostel === (string)$hostel->id
                                    ? 'selected' : '' }}>

                                {{ $hostel->hostel_name }}

                            </option>

                        @endforeach

                    </select>
                </div>

                <div class="col-md-3">

                    <button class="btn btn-primary w-100">
                        <i class="bi bi-search"></i>
                        Generate Report
                    </button>

                </div>

            </div>

        </form>

    </div>

    {{-- SUMMARY --}}

    <div class="row g-3 mb-4">

        <div class="col-6 col-lg-3">
            <div class="report-stat">
                <small>Active Residents</small>
                <h3>
                    {{ number_format($report['totals']['persons']) }}
                </h3>
            </div>
        </div>

        <div class="col-6 col-lg-3">
            <div class="report-stat">
                <small>Expected Rent</small>
                <h3>
                    ₹{{ number_format($report['totals']['expected'], 2) }}
                </h3>
            </div>
        </div>

        <div class="col-6 col-lg-3">
            <div class="report-stat">
                <small>Collected Amount</small>
                <h3 class="text-success">
                    ₹{{ number_format($report['totals']['collected'], 2) }}
                </h3>
            </div>
        </div>

        <div class="col-6 col-lg-3">
            <div class="report-stat">
                <small>Pending Amount</small>
                <h3 class="text-danger">
                    ₹{{ number_format($report['totals']['pending'], 2) }}
                </h3>
            </div>
        </div>

    </div>

    {{-- EXTRA SUMMARY --}}

    <div class="report-card">

        <div class="row g-3">

            <div class="col-md-3">
                <small class="text-muted">Total Discount</small>
                <h5 class="fw-bold">
                    ₹{{ number_format($report['totals']['discount'], 2) }}
                </h5>
            </div>

            <div class="col-md-3">
                <small class="text-muted">Total Fine</small>
                <h5 class="fw-bold">
                    ₹{{ number_format($report['totals']['fine'], 2) }}
                </h5>
            </div>

            <div class="col-md-3">
                <small class="text-muted">Collection Percentage</small>
                <h5 class="fw-bold text-primary">
                    {{ $report['totals']['expected'] > 0
                        ? number_format(
                            $report['totals']['collected']
                            / $report['totals']['expected'] * 100,
                            2
                        )
                        : '0.00' }}%
                </h5>
            </div>

            <div class="col-md-3">
                <small class="text-muted">Vacant Beds</small>
                <h5 class="fw-bold text-warning">
                    {{ number_format($report['totals']['vacant_beds'] ?? 0) }}
                </h5>
            </div>

        </div>

    </div>

    {{-- HOSTEL / ROOM WISE REPORT --}}

    <div class="report-card">

        <div class="d-flex justify-content-between
                    flex-wrap gap-2 mb-3">

            <h5 class="fw-bold mb-0">
                Hostel-wise Financial Details
            </h5>

            <span class="badge bg-primary">
                {{ $report['month'] }}
            </span>

        </div>

        <div class="table-responsive">

            <table class="table table-bordered table-hover align-middle">

                <thead>
                    <tr>
                        <th>Hostel / Room</th>
                        <th class="text-end">Active Persons</th>
                        <th class="text-end">Expected Rent</th>
                        <th class="text-end">Collected</th>
                        <th class="text-end">Discount</th>
                        <th class="text-end">Fine</th>
                        <th class="text-end">Pending</th>
                        <th class="text-end">Vacant Beds</th>
                    </tr>
                </thead>

                <tbody>

                    @forelse($report['hostels'] as $hostel)

                        {{-- HOSTEL TOTAL --}}

                        <tr class="hostel-heading">

                            <td>
                                <i class="bi bi-building"></i>
                                {{ $hostel['hostel_name'] }}
                                <small class="text-muted">
                                    ({{ $hostel['hostel_code'] }})
                                </small>
                            </td>

                            <td class="text-end">
                                {{ $hostel['persons'] }}
                            </td>

                            <td class="money">
                                ₹{{ number_format($hostel['expected'], 2) }}
                            </td>

                            <td class="money text-success">
                                ₹{{ number_format($hostel['collected'], 2) }}
                            </td>

                            <td class="money">
                                ₹{{ number_format($hostel['discount'], 2) }}
                            </td>

                            <td class="money">
                                ₹{{ number_format($hostel['fine'], 2) }}
                            </td>

                            <td class="money text-danger">
                                ₹{{ number_format($hostel['pending'], 2) }}
                            </td>

                            <td class="text-end">
                                <span class="vacant-badge {{ ($hostel['vacant_beds'] ?? 0) == 0 ? 'zero' : '' }}">
                                    {{ $hostel['vacant_beds'] ?? 0 }}
                                </span>
                            </td>

                        </tr>

                        {{-- ROOM DETAILS --}}

                        @foreach($hostel['rooms'] as $room)

                            <tr class="room-heading">

                                <td class="ps-4">
                                    <i class="bi bi-door-open"></i>
                                    {{ $room['room_no'] }}
                                </td>

                                <td class="text-end">
                                    {{ $room['persons'] }}
                                </td>

                                <td class="money">
                                    ₹{{ number_format($room['expected'], 2) }}
                                </td>

                                <td class="money text-success">
                                    ₹{{ number_format($room['collected'], 2) }}
                                </td>

                                <td class="money">
                                    ₹{{ number_format($room['discount'], 2) }}
                                </td>

                                <td class="money">
                                    ₹{{ number_format($room['fine'], 2) }}
                                </td>

                                <td class="money text-danger">
                                    ₹{{ number_format($room['pending'], 2) }}
                                </td>

                                <td class="text-end">
                                    <span class="vacant-badge {{ ($room['vacant_beds'] ?? 0) == 0 ? 'zero' : '' }}">
                                        {{ $room['vacant_beds'] ?? 0 }}
                                    </span>
                                </td>

                            </tr>

                        @endforeach

                    @empty

                        <tr>
                            <td colspan="8"
                                class="text-center text-muted py-4">

                                No financial records found
                                for this month.

                            </td>
                        </tr>

                    @endforelse

                </tbody>

                @if(count($report['hostels']) > 0)

                    <tfoot>

                        <tr class="table-dark fw-bold">

                            <td>GRAND TOTAL</td>

                            <td class="text-end">
                                {{ $report['totals']['persons'] }}
                            </td>

                            <td class="money">
                                ₹{{ number_format($report['totals']['expected'], 2) }}
                            </td>

                            <td class="money">
                                ₹{{ number_format($report['totals']['collected'], 2) }}
                            </td>

                            <td class="money">
                                ₹{{ number_format($report['totals']['discount'], 2) }}
                            </td>

                            <td class="money">
                                ₹{{ number_format($report['totals']['fine'], 2) }}
                            </td>

                            <td class="money">
                                ₹{{ number_format($report['totals']['pending'], 2) }}
                            </td>

                            <td class="text-end">
                                {{ number_format($report['totals']['vacant_beds'] ?? 0) }}
                            </td>

                        </tr>

                    </tfoot>

                @endif

            </table>

        </div>

    </div>

</div>

@endsection
