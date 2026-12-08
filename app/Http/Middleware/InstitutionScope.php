<?php

namespace App\Http\Middleware;

use App\Support\AccountSettings;
use App\Support\AdminScope;
use App\Support\SchemaCache;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class InstitutionScope
{
    // These roles must have an institution_id in their session; they can only see their school's data.
    const SCOPED_ROLES = [
        'school_nurse',
        'clinic_staff',
        'clinic_teacher',
        'class_adviser',
        'school_head',
        'feeding_coor',
        // One school's admin (AdminScope): without its school it covers nothing.
        'school_admin',
    ];

    // These roles see all schools — no institution filter applied. The session
    // value stays `system_admin`; the role is shown as the Super Admin.
    const ADMIN_ROLES = ['system_admin'];

    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->session()->has('active_role')) {
            return $next($request);
        }

        $role = (string) $request->session()->get('active_role');

        // A session still holding a role SIGLA no longer has (signed in before
        // the Nutrition Coordinator was removed) is signed out on every path.
        if (in_array($role, AccountSettings::RETIRED_ROLES, true) && ! $this->isSignInPage($request)) {
            $request->session()->invalidate();

            return redirect()->route('login');
        }

        if (in_array($role, self::SCOPED_ROLES, true)) {
            $institutionId = $request->session()->get('active_institution_id');

            // Every path, not only the signed-in prefixes: the JSON endpoints
            // under /api, the file downloads and the announcement and event
            // writes are school data too, and several of them filter by school
            // only `when` there is one. The sign-in pages are left alone, so
            // a stale session can always sign in again.
            if (! $institutionId && ! $this->isSignInPage($request)) {
                $request->session()->forget([
                    'active_role', 'active_name', 'active_username',
                    'active_school_name', 'active_institution_id',
                ]);

                return redirect()->route('login')
                    ->with('error', 'Your account has no school assigned. Contact the Super Admin.');
            }

            // A School Admin the Super Admin has removed is signed out on its
            // next request, not when its session happens to expire. One
            // lookup, only for this role, which only uses the admin pages.
            if ($role === AdminScope::SCHOOL_ADMIN && ! $this->isSignInPage($request)
                && ! $this->schoolAdminStillExists($request, (int) $institutionId)) {
                $request->session()->invalidate();

                return redirect()->route('login')
                    ->with('error', 'This admin account has been removed.');
            }
        }

        return $next($request);
    }

    private function schoolAdminStillExists(Request $request, int $institutionId): bool
    {
        if (! SchemaCache::hasTable('accounts')) {
            return false;
        }

        return DB::table('accounts')
            ->where('role', AdminScope::SCHOOL_ADMIN)
            ->where('institution_id', $institutionId)
            ->whereRaw('LOWER(TRIM(username)) = ?', [strtolower(trim((string) $request->session()->get('active_username', '')))])
            ->exists();
    }

    private function isSignInPage(Request $request): bool
    {
        return $request->is('/', 'login', 'admin-login', 'logout', 'account-request');
    }
}
