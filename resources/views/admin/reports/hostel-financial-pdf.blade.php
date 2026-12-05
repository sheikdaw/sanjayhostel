<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <title>Hostel Financial Report</title>

    <style>
        @page { margin: 16px; }
        body {
            font-family: DejaVu Sans, sans-serif;
            font-size: 8.5px;
            color: #222;
        }
        h2 { text-align: center; margin: 0 0 4px; font-size: 15px; }
        .subtitle { text-align: center; margin-bottom: 12px; color: #555; font-size: 9px; }

        table { width: 100%; border-collapse: collapse; margin-bottom: 10px; }
        th, td { border: 1px solid #ccc; padding: 3px 5px; }

        th { background: #e9edf5; font-size: 7.5px; text-transform: uppercase; }

        .right  { text-align: right; white-space: nowrap; }
        .center { text-align: center; }

        .hostel { background: #dce8ff; font-weight: bold; }
        .room   { background: #f1f4f8; font-weight: bold; }
        .bed    { font-size: 8px; }
        .bed.vacant { background: #fff7e6; color: #8a5a00; font-style: italic; }

        .total  { background: #26364a; color: #fff; font-weight: bold; }

        .green { color: #087a35; }
        .red   { color: #c62828; }

        .utr { font-size: 7px; color: #555; }

        .badge {
            display: inline-block;
            padding: 0 5px;
            border-radius: 8px;
            font-size: 7px;
            font-weight: bold;
        }
        .badge.active  { background: #d1fae5; color: #065f46; }
        .badge.vacant  { background: #fee2e2; color: #991b1b; }
    </style>
</head>

<body>

    <h2>HOSTEL FINANCIAL REPORT</h2>

    <div class="subtitle">
        Month: <strong>{{ $report['month'] }}</strong>
        &nbsp;|&nbsp;
        Generated On: {{ now()->format('d-m-Y h:i A') }}
    </div>

    {{-- ================= SUMMARY ================= --}}
    <table>
        <tr>
            <th>Active Residents</th>
            <th>Expected Rent</th>
            <th>Collected</th>
            <th>Discount</th>
            <th>Fine</th>
            <th>Pending</th>
            <th>Vacant Beds</th>
        </tr>
        <tr>
            <td class="right">{{ number_format($report['totals']['persons']) }}</td>
            <td class="right">Rs. {{ number_format($report['totals']['expected'], 2) }}</td>
            <td class="right green">Rs. {{ number_format($report['totals']['collected'], 2) }}</td>
            <td class="right">Rs. {{ number_format($report['totals']['discount'], 2) }}</td>
            <td class="right">Rs. {{ number_format($report['totals']['fine'], 2) }}</td>
            <td class="right red">Rs. {{ number_format($report['totals']['pending'], 2) }}</td>
            <td class="right">{{ number_format($report['totals']['vacant_beds'] ?? 0) }}</td>
        </tr>
    </table>

    {{-- ================= HOSTEL → ROOM → BED ================= --}}
    @foreach($report['hostels'] as $hostel)

        <h3 style="background:#eef2f9;padding:4px;margin:10px 0 3px;font-size:10px;border-left:4px solid #3b6bd6;">
            {{ $hostel['hostel_name'] }}
            @if(!empty($hostel['hostel_code']))
                <span style="color:#777;">({{ $hostel['hostel_code'] }})</span>
            @endif
        </h3>

        <table>
            <thead>
                <tr>
                    <th style="width:34%;">Room / Bed / Resident</th>
                    <th style="width:9%;" class="center">Status</th>
                    <th class="right">Expected</th>
                    <th class="right">Collected</th>
                    <th class="right">Discount</th>
                    <th class="right">Fine</th>
                    <th class="right">Pending</th>
                    <th class="right" style="width:12%;">UTR / Txn ID</th>
                </tr>
            </thead>

            <tbody>
                @foreach($hostel['rooms'] as $room)

                    {{-- ROOM ROW --}}
                    <tr class="room">
                        <td>Room {{ $room['room_no'] }}</td>
                        <td class="center">
                            <span class="badge billed residents">{{ $room['persons'] }} billed residents</span>
                            <span class="badge vacant">{{ $room['vacant_beds'] }} vacant</span>
                        </td>
                        <td class="right">{{ number_format($room['expected'], 2) }}</td>
                        <td class="right">{{ number_format($room['collected'], 2) }}</td>
                        <td class="right">{{ number_format($room['discount'], 2) }}</td>
                        <td class="right">{{ number_format($room['fine'], 2) }}</td>
                        <td class="right">{{ number_format($room['pending'], 2) }}</td>
                        <td></td>
                    </tr>

                    {{-- BED ROWS --}}
                    @foreach($room['beds'] as $bed)
                        <tr class="bed {{ $bed['status'] === 'VACANT' ? 'vacant' : '' }}">
                            <td style="padding-left:14px;">
                                Bed {{ $bed['bed_no'] }}
                                @if(!empty($bed['bed_type']))
                                    <span style="color:#888;">({{ $bed['bed_type'] }})</span>
                                @endif
                                @if(!empty($bed['resident_id']))
                                    — {{ $bed['name'] }}
                                    <span style="color:#888;">({{ $bed['code'] }})</span>
                                @endif
                            </td>
                            <td class="center">
                                <span class="badge {{ $bed['status'] === 'OCCUPIED' ? 'active' : 'vacant' }}">
                                    {{ $bed['status'] }}
                                </span>
                            </td>
                            <td class="right">{{ number_format($bed['expected'], 2) }}</td>
                            <td class="right green">{{ number_format($bed['collected'], 2) }}</td>
                            <td class="right">{{ number_format($bed['discount'], 2) }}</td>
                            <td class="right">{{ number_format($bed['fine'], 2) }}</td>
                            <td class="right red">{{ number_format($bed['pending'], 2) }}</td>
                            <td class="right utr">{{ $bed['utr_id'] ?: '—' }}</td>
                        </tr>
                    @endforeach

                @endforeach

                {{-- HOSTEL TOTAL --}}
                <tr class="hostel">
                    <td>HOSTEL TOTAL</td>
                    <td class="center">
                        {{ $hostel['persons'] }} billed residents / {{ $hostel['vacant_beds'] }} vacant
                    </td>
                    <td class="right">{{ number_format($hostel['expected'], 2) }}</td>
                    <td class="right">{{ number_format($hostel['collected'], 2) }}</td>
                    <td class="right">{{ number_format($hostel['discount'], 2) }}</td>
                    <td class="right">{{ number_format($hostel['fine'], 2) }}</td>
                    <td class="right">{{ number_format($hostel['pending'], 2) }}</td>
                    <td></td>
                </tr>
            </tbody>
        </table>

    @endforeach

    {{-- ================= GRAND TOTAL ================= --}}
    <table>
        <tr class="total">
            <td>GRAND TOTAL</td>
            <td class="center">
                {{ $report['totals']['persons'] }} billed residents / {{ $report['totals']['vacant_beds'] ?? 0 }} vacant
            </td>
            <td class="right">{{ number_format($report['totals']['expected'], 2) }}</td>
            <td class="right">{{ number_format($report['totals']['collected'], 2) }}</td>
            <td class="right">{{ number_format($report['totals']['discount'], 2) }}</td>
            <td class="right">{{ number_format($report['totals']['fine'], 2) }}</td>
            <td class="right">{{ number_format($report['totals']['pending'], 2) }}</td>
            <td></td>
        </tr>
    </table>

</body>
</html>
