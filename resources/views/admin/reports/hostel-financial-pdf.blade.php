<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <title>Hostel Financial Report</title>

    <style>
        @page { margin: 18px; }
        body {
            font-family: DejaVu Sans, sans-serif;
            font-size: 9px;
            color: #222;
        }
        h2 { text-align: center; margin: 0 0 4px; font-size: 16px; }
        .subtitle { text-align: center; margin-bottom: 14px; color: #555; font-size: 9px; }

        table { width: 100%; border-collapse: collapse; margin-bottom: 12px; }
        th, td { border: 1px solid #ccc; padding: 4px 5px; }

        th { background: #e9edf5; font-size: 8px; text-transform: uppercase; }

        .right { text-align: right; white-space: nowrap; }
        .center { text-align: center; }

        .hostel { background: #dce8ff; font-weight: bold; }
        .room   { background: #f1f4f8; font-weight: bold; }
        .total  { background: #26364a; color: #fff; font-weight: bold; }
        .vacant { background: #fff7e6; font-style: italic; color: #8a5a00; }

        .green { color: #087a35; }
        .red   { color: #c62828; }

        .utr { font-size: 7.5px; color: #555; }

        h3 {
            background: #eef2f9;
            padding: 5px;
            margin: 14px 0 4px;
            font-size: 11px;
            border-left: 4px solid #3b6bd6;
        }
    </style>
</head>

<body>

    <h2>HOSTEL FINANCIAL REPORT</h2>

    <div class="subtitle">
        Monthly Report: <strong>{{ $report['month'] }}</strong>
        &nbsp;|&nbsp;
        Generated On: {{ now()->format('d-m-Y h:i A') }}
    </div>

    {{-- ================= SUMMARY ================= --}}
    <table>
        <tr>
            <th>Total Residents</th>
            <th>Expected Rent</th>
            <th>Collected</th>
            <th>Discount</th>
            <th>Fine</th>
            <th>Pending</th>
        </tr>
        <tr>
            <td class="right">{{ number_format($report['totals']['persons']) }}</td>
            <td class="right">Rs. {{ number_format($report['totals']['expected'], 2) }}</td>
            <td class="right green">Rs. {{ number_format($report['totals']['collected'], 2) }}</td>
            <td class="right">Rs. {{ number_format($report['totals']['discount'], 2) }}</td>
            <td class="right">Rs. {{ number_format($report['totals']['fine'], 2) }}</td>
            <td class="right red">Rs. {{ number_format($report['totals']['pending'], 2) }}</td>
        </tr>
    </table>

    {{-- ================= HOSTEL-WISE DETAIL ================= --}}
    @foreach($report['hostels'] as $hostel)

        <h3>
            {{ $hostel['hostel_name'] }}
            @if(!empty($hostel['hostel_code']))
                <span style="color:#777;">({{ $hostel['hostel_code'] }})</span>
            @endif
        </h3>

        <table>
            <thead>
                <tr>
                    <th style="width:30%;">Room / Resident</th>
                    <th class="right" style="width:6%;">Persons</th>
                    <th class="right">Expected</th>
                    <th class="right">Collected</th>
                    <th class="right">Discount</th>
                    <th class="right">Fine</th>
                    <th class="right">Pending</th>
                    <th class="right" style="width:16%;">UTR / Txn ID</th>
                </tr>
            </thead>

            <tbody>
                @foreach($hostel['rooms'] as $room)

                    {{-- Room row --}}
                    <tr class="room">
                        <td>Room {{ $room['room_no'] }}</td>
                        <td class="right">{{ $room['persons'] }}</td>
                        <td class="right">{{ number_format($room['expected'], 2) }}</td>
                        <td class="right">{{ number_format($room['collected'], 2) }}</td>
                        <td class="right">{{ number_format($room['discount'], 2) }}</td>
                        <td class="right">{{ number_format($room['fine'], 2) }}</td>
                        <td class="right">{{ number_format($room['pending'], 2) }}</td>
                        <td></td>
                    </tr>

                    {{-- Resident rows --}}
                    @foreach($room['residents'] as $resident)
                        <tr>
                            <td style="padding-left:16px;">
                                {{ $resident['name'] }}
                                <span style="color:#888;">({{ $resident['code'] }})</span>
                            </td>
                            <td></td>
                            <td class="right">{{ number_format($resident['expected'], 2) }}</td>
                            <td class="right green">{{ number_format($resident['collected'], 2) }}</td>
                            <td class="right">{{ number_format($resident['discount'], 2) }}</td>
                            <td class="right">{{ number_format($resident['fine'], 2) }}</td>
                            <td class="right red">{{ number_format($resident['pending'], 2) }}</td>
                            <td class="right utr">{{ $resident['utr_id'] ?: '—' }}</td>
                        </tr>
                    @endforeach

                @endforeach

                {{-- Vacant beds row --}}
                @if(!empty($hostel['vacant_beds']))
                    <tr class="vacant">
                        <td colspan="1">Vacant Beds</td>
                        <td class="right">{{ $hostel['vacant_beds'] }}</td>
                        <td class="right">—</td>
                        <td class="right">—</td>
                        <td class="right">—</td>
                        <td class="right">—</td>
                        <td class="right">—</td>
                        <td></td>
                    </tr>
                @endif

                {{-- Hostel total --}}
                <tr class="hostel">
                    <td>HOSTEL TOTAL</td>
                    <td class="right">{{ $hostel['persons'] }}</td>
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
            <td class="right">{{ number_format($report['totals']['persons']) }}</td>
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
