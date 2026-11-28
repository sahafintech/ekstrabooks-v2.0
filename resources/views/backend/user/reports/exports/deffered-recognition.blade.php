<table>
    <tr>
        <td colspan="14" style="font-weight: bold; font-size: 14px;">Deferred Revenue Recognition Export</td>
    </tr>
    <tr>
        <td colspan="14">Exported at: {{ $exportedAt }} | As of: {{ $today }}</td>
    </tr>
    <tr></tr>
    <tr>
        <td style="background-color: lightgray; font-weight: bold;">invoice_number</td>
        <td style="background-color: lightgray; font-weight: bold;">title</td>
        <td style="background-color: lightgray; font-weight: bold;">customer</td>
        <td style="background-color: lightgray; font-weight: bold;">invoice_period_start</td>
        <td style="background-color: lightgray; font-weight: bold;">invoice_period_end</td>
        <td style="background-color: lightgray; font-weight: bold;">currency</td>
        <td style="background-color: lightgray; font-weight: bold;">invoice_total</td>
        <td style="background-color: lightgray; font-weight: bold;">invoice_earned</td>
        <td style="background-color: lightgray; font-weight: bold;">invoice_unearned</td>
        <td style="background-color: lightgray; font-weight: bold;">invoice_status</td>
        <td style="background-color: lightgray; font-weight: bold;">due_pending_count</td>
        <td style="background-color: lightgray; font-weight: bold;">period_start</td>
        <td style="background-color: lightgray; font-weight: bold;">period_end</td>
        <td style="background-color: lightgray; font-weight: bold;">days</td>
        <td style="background-color: lightgray; font-weight: bold;">period_amount</td>
        <td style="background-color: lightgray; font-weight: bold;">period_status</td>
    </tr>
    <tbody>
        @forelse($rows as $row)
            <tr>
                <td>{{ $row['invoice_number'] }}</td>
                <td>{{ $row['title'] }}</td>
                <td>{{ $row['customer'] }}</td>
                <td>{{ $row['invoice_period_start'] }}</td>
                <td>{{ $row['invoice_period_end'] }}</td>
                <td>{{ $row['currency'] }}</td>
                <td>{{ $row['invoice_total'] }}</td>
                <td>{{ $row['invoice_earned'] }}</td>
                <td>{{ $row['invoice_unearned'] }}</td>
                <td>{{ $row['invoice_status'] }}</td>
                <td>{{ $row['due_pending_count'] }}</td>
                <td>{{ $row['period_start'] }}</td>
                <td>{{ $row['period_end'] }}</td>
                <td>{{ $row['days'] }}</td>
                <td>{{ $row['period_amount'] }}</td>
                <td>{{ $row['period_status'] }}</td>
            </tr>
        @empty
            <tr>
                <td colspan="16">No deferred recognition data found for the selected filters.</td>
            </tr>
        @endforelse
    </tbody>
</table>
