<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class TrackTenantSession
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = Auth::guard('web')->user();

        if (! $user || ! $request->hasSession() || ! $user->tenant_id) {
            return $next($request);
        }

        $sessionKey = hash('sha256', $request->session()->getId());
        $existing = DB::table('tenant_user_sessions')->where('session_key', $sessionKey)->first();

        if ($existing?->revoked_at) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect()->route('login')->with('error', 'This session was signed out. Please sign in again.');
        }

        DB::table('tenant_user_sessions')->updateOrInsert(
            ['session_key' => $sessionKey],
            [
                'tenant_id' => $user->tenant_id,
                'user_id' => $user->id,
                'ip_address' => $request->ip(),
                'user_agent' => substr((string) $request->userAgent(), 0, 2000),
                'last_activity' => now(),
                'revoked_at' => null,
                'updated_at' => now(),
                'created_at' => $existing?->created_at ?? now(),
            ]
        );

        $today = now()->toDateString();
        $day = DB::table('tenant_session_days')
            ->where('session_key', $sessionKey)
            ->where('activity_date', $today)
            ->first();

        if ($day) {
            DB::table('tenant_session_days')->where('id', $day->id)->update([
                'last_activity' => now(),
                'request_count' => $day->request_count + 1,
                'updated_at' => now(),
            ]);
        } else {
            DB::table('tenant_session_days')->insert([
                'session_key' => $sessionKey,
                'tenant_id' => $user->tenant_id,
                'user_id' => $user->id,
                'activity_date' => $today,
                'first_activity' => now(),
                'last_activity' => now(),
                'request_count' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        return $next($request);
    }
}
