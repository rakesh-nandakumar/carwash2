<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>{{ $tenant->name }} - Connected sessions</title>
    <style>
        body { font: 12px Arial, sans-serif; color: #172033; margin: 24px; }
        h1 { font-size: 20px; margin: 0 0 5px; }
        p { color: #526078; margin: 0 0 18px; }
        table { width: 100%; border-collapse: collapse; }
        th, td { border-bottom: 1px solid #dce2ea; padding: 8px; text-align: left; vertical-align: top; overflow-wrap: anywhere; }
        th { background: #eef2f7; font-size: 10px; text-transform: uppercase; }
        .actions { margin-bottom: 18px; }
        @media print { body { margin: 12mm; } .actions { display: none; } thead { display: table-header-group; } tr { page-break-inside: avoid; } }
    </style>
</head>
<body>
    <div class="actions"><button onclick="window.print()">Print / Save as PDF</button></div>
    <h1>{{ $tenant->name }} — Session activity for {{ $date }}</h1>
    <p>Generated {{ now()->format('Y-m-d H:i') }} · Activity span is first-to-last recorded request, not continuous active time.</p>
    <table>
        <thead><tr><th>User</th><th>Email</th><th>Session started</th><th>First activity</th><th>Last activity</th><th>Span (min)</th><th>Requests</th><th>Browser / device</th><th>IP address</th><th>Status</th></tr></thead>
        <tbody>
        @forelse($sessions as $session)
            <tr>
                <td>{{ $session->user_name }}</td>
                <td>{{ $session->user_email }}</td>
                <td>{{ $session->session_started_at && \Illuminate\Support\Carbon::parse($session->session_started_at)->toDateString() === $date ? \Illuminate\Support\Carbon::parse($session->session_started_at)->format('H:i:s') : 'Before this day' }}</td>
                <td>{{ \Illuminate\Support\Carbon::parse($session->first_activity)->format('H:i:s') }}</td>
                <td>{{ \Illuminate\Support\Carbon::parse($session->last_activity)->format('H:i:s') }}</td>
                <td>{{ \Illuminate\Support\Carbon::parse($session->last_activity)->diffInMinutes(\Illuminate\Support\Carbon::parse($session->first_activity), true) }}</td>
                <td>{{ $session->request_count }}</td>
                <td>{{ $session->user_agent ?: 'Unknown browser' }}</td>
                <td>{{ $session->ip_address ?: 'Unknown' }}</td>
                <td>{{ $session->revoked_at ? 'Signed out' : 'Active / not revoked' }}</td>
            </tr>
        @empty
            <tr><td colspan="10">No session activity recorded for this day.</td></tr>
        @endforelse
        </tbody>
    </table>
    <script>window.addEventListener('load', () => window.print());</script>
</body>
</html>
