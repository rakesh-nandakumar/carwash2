@extends('central.layouts.central')

@section('title', 'Sessions — '.$tenant->name.' — Master Control')

@section('content')
    <h2>{{ $tenant->name }} — Connected sessions</h2>
    <p class="sub">Daily sign-in and request activity for this tenant. Activity span runs from the first recorded request to the last; it is not continuous active time.</p>

    <div class="tabs">
        <a href="{{ route('central.tenants.show', $tenant) }}">Overview</a>
        <a href="{{ route('central.tenants.settings', $tenant) }}">Settings</a>
        <a href="{{ route('central.tenants.modules', $tenant) }}">Modules</a>
        <a href="{{ route('central.tenants.tills', $tenant) }}">Tills</a>
        <a href="{{ route('central.tenants.audit', $tenant) }}">Audit</a>
        <a class="active" href="{{ route('central.tenants.sessions', $tenant) }}">Sessions</a>
    </div>

    @if(session('success'))<div class="flash success">{{ session('success') }}</div>@endif
    @if(session('info'))<div class="flash">{{ session('info') }}</div>@endif

    <div class="card">
        <div style="display:flex;gap:8px;justify-content:flex-end;margin-bottom:16px;">
            <form method="GET" action="{{ route('central.tenants.sessions', $tenant) }}" style="display:flex;gap:8px;align-items:center;margin-right:auto">
                <label style="margin:0">Day <input type="date" name="date" value="{{ $date }}" onchange="this.form.submit()"></label>
                <button class="btn btn-secondary" type="submit">Show day</button>
            </form>
            <a class="btn btn-secondary" href="{{ route('central.tenants.sessions.json', [$tenant, 'date' => $date]) }}">Download JSON</a>
            <a class="btn btn-secondary" href="{{ route('central.tenants.sessions.print', [$tenant, 'date' => $date]) }}" target="_blank" rel="noopener">Print / Save PDF</a>
        </div>
        @if($sessions->isEmpty())
            <p>No session activity recorded for {{ $date }}.</p>
        @else
            <div style="overflow-x:auto">
                <table>
                    <thead><tr><th>User</th><th>Session started</th><th>First activity</th><th>Last activity</th><th>Span</th><th>Requests</th><th>Browser / device</th><th>IP address</th><th></th></tr></thead>
                    <tbody>
                    @foreach($sessions as $session)
                        <tr>
                            <td>{{ $session->user_name }}<br><small>{{ $session->user_email }}</small></td>
                            <td style="white-space:nowrap">{{ $session->session_started_at && \Illuminate\Support\Carbon::parse($session->session_started_at)->toDateString() === $date ? \Illuminate\Support\Carbon::parse($session->session_started_at)->format('H:i:s') : 'Before this day' }}</td>
                            <td style="white-space:nowrap">{{ \Illuminate\Support\Carbon::parse($session->first_activity)->format('H:i:s') }}</td>
                            <td style="white-space:nowrap">{{ \Illuminate\Support\Carbon::parse($session->last_activity)->format('H:i:s') }}</td>
                            <td style="white-space:nowrap">{{ \Illuminate\Support\Carbon::parse($session->last_activity)->diffInMinutes(\Illuminate\Support\Carbon::parse($session->first_activity), true) }} min</td>
                            <td>{{ $session->request_count }}</td>
                            <td style="max-width:420px;overflow-wrap:anywhere">{{ $session->user_agent ?: 'Unknown browser' }}</td>
                            <td>{{ $session->ip_address ?: 'Unknown' }}</td>
                            <td>@if(!$session->revoked_at)<form method="POST" action="{{ route('central.tenants.sessions.revoke', [$tenant, $session->session_key]) }}" onsubmit="return confirm('Sign out this session?')">@csrf<button class="btn btn-danger" type="submit">Sign out</button></form>@else<strong>Signed out</strong>@endif</td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>
@endsection
