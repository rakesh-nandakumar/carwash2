@extends('central.layouts.central')

@section('title', 'Sessions — '.$tenant->name.' — Master Control')

@section('content')
    <h2>{{ $tenant->name }} — Connected sessions</h2>
    <p class="sub">Recent signed-in browsers for this tenant. IP addresses and browser details can change and are shown as supporting information.</p>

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
        @if($sessions->isEmpty())
            <p>No active sessions found. A session appears after a user makes a request while signed in.</p>
        @else
            <div style="overflow-x:auto">
                <table>
                    <thead><tr><th>User</th><th>Browser / device</th><th>IP address</th><th>Last activity</th><th></th></tr></thead>
                    <tbody>
                    @foreach($sessions as $session)
                        <tr>
                            <td>{{ $session->user_name }}<br><small>{{ $session->user_email }}</small></td>
                            <td style="max-width:420px;overflow-wrap:anywhere">{{ $session->user_agent ?: 'Unknown browser' }}</td>
                            <td>{{ $session->ip_address ?: 'Unknown' }}</td>
                            <td style="white-space:nowrap">{{ \Illuminate\Support\Carbon::parse($session->last_activity)->diffForHumans() }}</td>
                            <td><form method="POST" action="{{ route('central.tenants.sessions.revoke', [$tenant, $session->session_key]) }}" onsubmit="return confirm('Sign out this session?')">@csrf<button class="btn btn-danger" type="submit">Sign out</button></form></td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>
@endsection
