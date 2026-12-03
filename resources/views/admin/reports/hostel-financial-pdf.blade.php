
<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">

    <title>Hostel Financial Report</title>

    <style>
        body {
            font-family: DejaVu Sans, sans-serif;
            font-size: 10px;
            color: #222;
        }

        h2 {
            text-align: center;
            margin-bottom: 5px;
        }

        .subtitle {
            text-align: center;
            margin-bottom: 20px;
            color: #555;
        }

        table {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 15px;
        }

        th, td {
            border: 1px solid #ccc;
            padding: 6px;
        }

        th {
            background: #e9edf5;
        }

        .right {
            text-align: right;
        }

        .hostel {
            background: #dce8ff;
            font-weight: bold;
        }

        .room {
            background: #f1f4f8;
            font-weight: bold;
        }

        .total {
            background: #26364a;
            color: #fff;
            font-weight: bold;
        }

        .green {
            color: #087a35;
        }

        .red {
            color: #c62828;
        }
    </style>
</head>

<body>

    <h2>HOSTEL FINANCIAL REPORT</h2>

    <div class="subtitle">
        Monthly Report: {{ $report['month'] }}
        <br>
        Generated On: {{ now()->format('d-m-Y h:i A') }}
    </div>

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
            <td class="right">
                {{ $report['totals']['persons'] }}
            </td>

            <td class="right">
                Rs. {{ number_format($report['totals']['expected'], 2) }}
            </td>

            <td class="right green">
                Rs. {{ number_format($report['totals']['collected'], 2) }}
            </td>

            <td class="right">
                Rs. {{ number_format($report['totals']['discount'], 2) }}
            </td>

            <td class="right">
                Rs. {{ number_format($report['totals']['fine'], 2) }}
            </td>

            <td class="right red">
                Rs. {{ number_format($report['totals']['pending'], 2) }}
            </td>
        </tr>
    </table>

    @foreach($report['hostels'] as $hostel)

        <h3>{{ $hostel['hostel_name'] }}</h3>

        <table>

            <thead>
                <tr>
                    <th>Room</th>
                    <th class="right">Persons</th>
                    <th class="right">Expected</th>
                    <th class="right">Collected</th>
                    <th class="right">Discount</th>
                    <th class="right">Fine</th>
                    <th class="right">Pending</th>
                </tr>
            </thead>

            <tbody>

                @foreach($hostel['rooms'] as $room)

                    <tr class="room">
                        <td>{{ $room['room_no'] }}</td>

                        <td class="right">
                            {{ $room['persons'] }}
                        </td>

                        <td class="right">
                            {{ number_format($room['expected'], 2) }}
                        </td>

                        <td class="right">
                            {{ number_format($room['collected'], 2) }}
                        </td>

                        <td class="right">
                            {{ number_format($room['discount'], 2) }}
                        </td>

                        <td class="right">
                            {{ number_format($room['fine'], 2) }}
                        </td>

                        <td class="right">
                            {{ number_format($room['pending'], 2) }}
                        </td>
                    </tr>

                    @foreach($room['residents'] as $resident)

                        <tr>
                            <td style="padding-left: 18px;">
                                {{ $resident['name'] }}
                                ({{ $resident['code'] }})
                            </td>

                            <td></td>

                            <td class="right">
                                {{ number_format($resident['expected'], 2) }}
                            </td>

                            <td class="right">
                                {{ number_format($resident['collected'], 2) }}
                            </td>

                            <td class="right">
                                {{ number_format($resident['discount'], 2) }}
                            </td>

                            <td class="right">
                                {{ number_format($resident['fine'], 2) }}
                            </td>

                            <td class="right">
                                {{ number_format($resident['pending'], 2) }}
                            </td>
                        </tr>

                    @endforeach

                @endforeach

                <tr class="hostel">
                    <td>HOSTEL TOTAL</td>

                    <td class="right">
                        {{ $hostel['persons'] }}
                    </td>

                    <td class="right">
                        {{ number_format($hostel['expected'], 2) }}
                    </td>

                    <td class="right">
                        {{ number_format($hostel['collected'], 2) }}
                    </td>

                    <td class="right">
                        {{ number_format($hostel['discount'], 2) }}
                    </td>

                    <td class="right">
                        {{ number_format($hostel['fine'], 2) }}
                    </td>

                    <td class="right">
                        {{ number_format($hostel['pending'], 2) }}
                    </td>
                </tr>

            </tbody>

        </table>

    @endforeach

    <table>
        <tr class="total">
            <td>GRAND TOTAL</td>
            <td class="right">
                {{ $report['totals']['persons'] }}
            </td>
            <td class="right">
                {{ number_format($report['totals']['expected'], 2) }}
            </td>
            <td class="right">
                {{ number_format($report['totals']['collected'], 2) }}
            </td>
            <td class="right">
                {{ number_format($report['totals']['discount'], 2) }}
            </td>
            <td class="right">
                {{ number_format($report['totals']['fine'], 2) }}
            </td>
            <td class="right">
                {{ number_format($report['totals']['pending'], 2) }}
            </td>
        </tr>
    </table>

</body>
</html>
