<?php

namespace App\Http\Controllers\Central;

use App\Http\Controllers\Controller;
use App\Models\Tenant;
use App\Services\AuditService;
use App\Services\CurrentContext;
use App\Services\TenantModules;
use App\Support\ModuleCatalog;
use App\Support\TenantStatus;
use Database\Seeders\SettingsSeeder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;

/**
 * How master control provisions and manages tenant rows. A tenant's own
 * users/settings/modules are reachable from here for the platform operator.
 */
class TenantController extends Controller
{
    public function index(Request $request)
    {
        $tenants = Tenant::query()
            ->withCount(['users'])
            ->when($request->filled('q'), fn ($q, $v) => $q->where('name', 'like', "%{$v}%")->orWhere('slug', 'like', "%{$v}%"))
            ->orderBy('name')
            ->get();

        return view('central.tenants.index', compact('tenants'));
    }

    public function create()
    {
        return view('central.tenants.create');
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'slug' => ['required', 'string', 'max:63', 'alpha_dash', 'lowercase', Rule::unique('tenants', 'slug'), new \App\Rules\ReservedSlug],
            'status' => ['nullable', 'string', Rule::in([TenantStatus::TRIAL, TenantStatus::ACTIVE, TenantStatus::SUSPENDED, TenantStatus::CANCELLED])],
            'trial_ends_at' => ['nullable', 'date'],
            'admin_email' => ['required', 'string', 'email', 'max:255'],
            'admin_name' => ['nullable', 'string', 'max:150'],
            'till_name' => ['required', 'string', 'max:255'],
            'till_code' => ['required', 'string', 'max:50'],
            'till_opening_balance' => ['required', 'numeric', 'min:0'],
            'till_description' => ['nullable', 'string', 'max:1000'],
        ]);

        $tenant = Tenant::create([
            'name' => $data['name'],
            'slug' => $data['slug'],
            'status' => $data['status'] ?? TenantStatus::ACTIVE,
            'trial_ends_at' => $data['trial_ends_at'] ?? null,
            'created_by' => $request->user('central')->id,
        ]);

        $tillConfig = [
            'name' => $data['till_name'],
            'code' => $data['till_code'],
            'opening_balance' => $data['till_opening_balance'],
            'description' => $data['till_description'] ?? null,
        ];

        app(\App\Services\TenantProvisioning::class)->provision($tenant, $data['admin_email'], $data['admin_name'] ?? null, $tillConfig);

        return redirect()->route('central.tenants.show', $tenant)
            ->with('success', 'Tenant provisioned. It is now reachable at /'.$tenant->slug.'/login (access via impersonation).');
    }

    public function show(Tenant $tenant)
    {
        $tenant->loadCount(['users', 'auditLogs']);

        $modules = $this->modulesFor($tenant);
        $owner = $this->ownerAdmin($tenant);
        $settingsStats = collect(SettingsSeeder::definitions())->count();

        return view('central.tenants.show', compact('tenant', 'modules', 'owner', 'settingsStats'));
    }

    public function tills(Tenant $tenant)
    {
        $tills = app(CurrentContext::class)->runForTenant($tenant->id, function () use ($tenant) {
            return \App\Models\Till::with('currentUser')
                ->orderBy('name')
                ->get();
        });

        return view('central.tenants.tills', compact('tenant', 'tills'));
    }

    public function createTill(Request $request, Tenant $tenant)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'code' => ['required', 'string', 'max:50'],
            'description' => ['nullable', 'string', 'max:1000'],
            'location' => ['nullable', 'string', 'max:255'],
            'opening_balance' => ['required', 'numeric', 'min:0'],
        ]);

        // Create till
        app(CurrentContext::class)->runForTenant($tenant->id, function () use ($data) {
            \App\Models\Till::create([
                'name' => $data['name'],
                'code' => $data['code'],
                'description' => $data['description'] ?? null,
                'location' => $data['location'] ?? null,
                'opening_balance' => $data['opening_balance'],
                'is_active' => true,
            ]);
        });

        // Log till creation in the tenant's context
        app(AuditService::class)->log(
            'till.created',
            "Till '{$data['name']}' created for tenant '{$tenant->name}'",
            'info',
            'central_admin',
            $request->user('central')->email,
            [
                'tenant_id' => $tenant->id,
                'tenant_name' => $tenant->name,
                'till_name' => $data['name'],
                'till_code' => $data['code'],
            ],
            false,
            $tenant->id
        );

        return back()->with('success', 'Till created successfully.');
    }

    public function update(Request $request, Tenant $tenant)
    {
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:150'],
            'status' => ['sometimes', 'string', Rule::in([TenantStatus::TRIAL, TenantStatus::ACTIVE, TenantStatus::SUSPENDED, TenantStatus::CANCELLED])],
            'trial_ends_at' => ['sometimes', 'nullable', 'date'],
        ]);

        $tenant->update([...$data, 'updated_by' => $request->user('central')->id]);

        // Log tenant update in the tenant's context
        app(AuditService::class)->log(
            'tenant.updated',
            "Tenant '{$tenant->name}' updated",
            'info',
            'central_admin',
            $request->user('central')->email,
            [
                'tenant_id' => $tenant->id,
                'tenant_name' => $tenant->name,
                'changes' => $data,
            ],
            false,
            $tenant->id
        );

        return back()->with('success', 'Tenant updated.');
    }

    public function suspend(Request $request, Tenant $tenant)
    {
        abort_if($tenant->isSuspended(), 422, 'Tenant is already suspended.');

        $tenant->update([
            'status' => TenantStatus::SUSPENDED,
            'updated_by' => $request->user('central')->id,
        ]);

        // Log tenant suspension in the tenant's context
        app(AuditService::class)->log(
            'tenant.suspended',
            "Tenant '{$tenant->name}' suspended",
            'warning',
            'central_admin',
            $request->user('central')->email,
            [
                'tenant_id' => $tenant->id,
                'tenant_name' => $tenant->name,
            ],
            false,
            $tenant->id
        );

        return back()->with('success', 'Tenant suspended.');
    }

    public function resume(Request $request, Tenant $tenant)
    {
        abort_unless($tenant->isSuspended(), 422, 'Only a suspended tenant can be resumed.');

        $tenant->update([
            'status' => TenantStatus::ACTIVE,
            'updated_by' => $request->user('central')->id,
        ]);

        // Log tenant resume in the tenant's context
        app(AuditService::class)->log(
            'tenant.resumed',
            "Tenant '{$tenant->name}' resumed",
            'info',
            'central_admin',
            $request->user('central')->email,
            [
                'tenant_id' => $tenant->id,
                'tenant_name' => $tenant->name,
            ],
            false,
            $tenant->id
        );

        return back()->with('success', 'Tenant resumed.');
    }

    /**
     * Regenerates the tenant admin's password (never-communicated by design —
     * impersonation is the access path, see TenantProvisioning). Defaults to
     * "password" so operators can hand over a known one; the caller may
     * override it. The password is returned here and nowhere else.
     */
    public function resetAdminPassword(Request $request, Tenant $tenant)
    {
        $admin = $this->ownerAdmin($tenant);
        abort_if($admin === null, 422, 'This tenant has no administrator user yet.');

        $data = $request->validate([
            'password' => ['sometimes', 'nullable', 'string', 'min:8'],
        ]);

        $password = $data['password'] ?? 'password';

        app(CurrentContext::class)->runForTenant($tenant->id, function () use ($admin, $password): void {
            $admin->update(['password' => $password]);
        });

        return back()->with('success', "Password reset to \"{$password}\" for {$admin->email}.");
    }

    /**
     * This tenant's full audit trail — the master-control view of everything
     * that happened inside the tenant AND every central action on it.
     */
    public function auditLogs(Request $request, Tenant $tenant)
    {
        $logs = \App\Models\AuditLog::query()
            ->withoutTenantScope()
            ->where('tenant_id', $tenant->id)
            ->latest('created_at')
            ->paginate(20);

        return view('central.tenants.audit', compact('tenant', 'logs'));
    }

    public function sessions(Tenant $tenant)
    {
        $date = request()->validate(['date' => ['nullable', 'date']])['date'] ?? now()->toDateString();
        $sessions = $this->sessionDays($tenant, $date);

        return view('central.tenants.sessions', compact('tenant', 'sessions', 'date'));
    }

    public function exportSessionsJson(Tenant $tenant)
    {
        $date = request()->validate(['date' => ['nullable', 'date']])['date'] ?? now()->toDateString();
        $sessions = $this->sessionDays($tenant, $date);
        $filename = $tenant->slug.'-sessions-'.$date.'.json';
        $rows = $sessions->map(fn ($session) => [
            'user' => ['name' => $session->user_name, 'email' => $session->user_email],
            'session_started_at' => $session->session_started_at,
            'first_activity' => $session->first_activity,
            'last_activity' => $session->last_activity,
            'activity_span_minutes' => \Illuminate\Support\Carbon::parse($session->last_activity)
                ->diffInMinutes(\Illuminate\Support\Carbon::parse($session->first_activity), true),
            'request_count' => (int) $session->request_count,
            'browser_device' => $session->user_agent ?: 'Unknown browser',
            'ip_address' => $session->ip_address ?: 'Unknown',
            'status' => $session->revoked_at ? 'signed_out' : 'active_or_not_revoked',
        ])->values();

        return response()->streamDownload(
            fn () => print json_encode([
                'tenant' => ['name' => $tenant->name, 'slug' => $tenant->slug],
                'activity_date' => $date,
                'generated_at' => now()->toIso8601String(),
                'sessions' => $rows,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            $filename,
            ['Content-Type' => 'application/json; charset=UTF-8']
        );
    }

    public function printSessions(Tenant $tenant)
    {
        $date = request()->validate(['date' => ['nullable', 'date']])['date'] ?? now()->toDateString();
        $sessions = $this->sessionDays($tenant, $date);

        return view('central.tenants.sessions-print', compact('tenant', 'sessions', 'date'));
    }

    private function sessionDays(Tenant $tenant, string $date)
    {
        return DB::table('tenant_session_days as days')
            ->join('users', 'users.id', '=', 'days.user_id')
            ->leftJoin('tenant_user_sessions as sessions', 'sessions.session_key', '=', 'days.session_key')
            ->where('days.tenant_id', $tenant->id)
            ->whereDate('days.activity_date', $date)
            ->select(
                'days.*',
                'users.name as user_name',
                'users.email as user_email',
                'sessions.created_at as session_started_at',
                'sessions.ip_address',
                'sessions.user_agent',
                'sessions.revoked_at'
            )
            ->orderBy('days.first_activity')
            ->get();
    }

    public function revokeSession(Tenant $tenant, string $sessionKey)
    {
        $updated = DB::table('tenant_user_sessions')
            ->where('session_key', $sessionKey)
            ->where('tenant_id', $tenant->id)
            ->whereNull('revoked_at')
            ->update(['revoked_at' => now(), 'updated_at' => now()]);

        return back()->with($updated ? 'success' : 'info', $updated ? 'Session signed out.' : 'That session is no longer active.');
    }

    private function modulesFor(Tenant $tenant): array
    {
        $enabled = TenantModules::enabledKeysFor($tenant->id);

        return collect(ModuleCatalog::definitions())->map(fn (array $definition, string $key) => [
            'key' => $key,
            'name' => $definition['name'],
            'description' => $definition['description'],
            'enabled' => $enabled->contains($key),
        ])->values()->all();
    }

    /**
     * Fresh the tenant's data by clearing specified tables for this tenant.
     * This is a destructive operation that cannot be undone.
     */
    public function freshData(Request $request, Tenant $tenant)
    {
        // Add confirmation check
        if ($request->input('confirm') !== 'FRESH') {
            return back()->with('error', 'Please type "FRESH" to confirm this destructive operation.');
        }

        // Tables to clear for this tenant - in dependency order (children first)
        $tables = [
            // Invoice-related (must be deleted before jobs due to foreign key)
            'invoice_items',
            'payments', // includes cheque data
            'invoices',

            // Job-related
            'job_status_history',
            'job_parts',
            'job_services',
            'additional_work_requests',
            'jobs',

            // Vehicle-related
            'vehicles',

            // Customer-related
            'customers',

            // Appointment-related
            'appointments',

            // Notification-related
            'notifications',

            // Till-related (clear amounts but keep the till record)
            'cash_movements',
            'till_closures',

            // Audit logs
            'audit_logs',
        ];

        DB::beginTransaction();

        try {
            $deletedCounts = [];

            // Delete tables with tenant_id directly
            foreach ($tables as $table) {
                if (Schema::hasTable($table)) {
                    $count = DB::table($table)
                        ->where('tenant_id', $tenant->id)
                        ->delete();

                    if ($count > 0) {
                        $deletedCounts[$table] = $count;
                    }
                }
            }

            // Delete GRN and related tables through models (to handle missing tenant_id)
            $goodsReceiptIds = DB::table('goods_receipts')
                ->whereIn('supplier_id', function ($query) use ($tenant) {
                    $query->select('id')
                        ->from('suppliers')
                        ->where('tenant_id', $tenant->id);
                })
                ->pluck('id');

            if ($goodsReceiptIds->isNotEmpty()) {
                $deletedCounts['goods_receipt_items'] = DB::table('goods_receipt_items')
                    ->whereIn('goods_receipt_id', $goodsReceiptIds)
                    ->delete();
                $deletedCounts['goods_receipts'] = DB::table('goods_receipts')
                    ->whereIn('id', $goodsReceiptIds)
                    ->delete();
            }

            // Delete Return GRN and related tables through models
            $returnGrnIds = DB::table('return_grns')
                ->whereIn('supplier_id', function ($query) use ($tenant) {
                    $query->select('id')
                        ->from('suppliers')
                        ->where('tenant_id', $tenant->id);
                })
                ->pluck('id');

            if ($returnGrnIds->isNotEmpty()) {
                $deletedCounts['return_grn_items'] = DB::table('return_grn_items')
                    ->whereIn('return_grn_id', $returnGrnIds)
                    ->delete();
                $deletedCounts['return_grns'] = DB::table('return_grns')
                    ->whereIn('id', $returnGrnIds)
                    ->delete();
            }

            // Delete suppliers
            $supplierCount = DB::table('suppliers')
                ->where('tenant_id', $tenant->id)
                ->delete();
            if ($supplierCount > 0) {
                $deletedCounts['suppliers'] = $supplierCount;
            }

            // Delete stock_adjustments through products (which have tenant_id)
            $stockAdjustmentCount = DB::table('stock_adjustments')
                ->whereIn('product_id', function ($query) use ($tenant) {
                    $query->select('id')
                        ->from('products')
                        ->where('tenant_id', $tenant->id);
                })
                ->delete();
            if ($stockAdjustmentCount > 0) {
                $deletedCounts['stock_adjustments'] = $stockAdjustmentCount;
            }

            // Reset till opening balances to 0 (keep the till record)
            $tillResetCount = DB::table('tills')
                ->where('tenant_id', $tenant->id)
                ->update(['opening_balance' => 0]);
            if ($tillResetCount > 0) {
                $deletedCounts['tills_reset'] = $tillResetCount;
            }

            DB::commit();

            // Log the data fresh operation
            app(AuditService::class)->log(
                'tenant.data_freshed',
                "Tenant '{$tenant->name}' data cleared from " . count($deletedCounts) . " tables",
                'warning',
                'central_admin',
                $request->user('central')->email,
                [
                    'tenant_id' => $tenant->id,
                    'tenant_name' => $tenant->name,
                    'deleted_counts' => $deletedCounts,
                ],
                false,
                $tenant->id
            );

            return back()->with('success', 'Tenant data freshed successfully. Cleared ' . array_sum($deletedCounts) . ' records from ' . count($deletedCounts) . ' tables.');
        } catch (\Exception $e) {
            DB::rollBack();
            return back()->with('error', 'Failed to fresh tenant data: ' . $e->getMessage());
        }
    }

    /**
     * The tenant's administrator user — role_user → roles.slug = 'super_admin',
     * falling back to users.role === 'super_admin', then 'owner'.
     */
    private function ownerAdmin(Tenant $tenant): ?\App\Models\User
    {
        return \App\Models\User::query()
            ->withoutTenantScope()
            ->where('tenant_id', $tenant->id)
            ->where(function ($q) {
                $q->whereHas('roles', fn ($qq) => $qq->where('slug', 'super_admin'))
                    ->orWhereIn('role', ['super_admin', 'owner']);
            })
            ->orderBy('id')
            ->first();
    }
}
