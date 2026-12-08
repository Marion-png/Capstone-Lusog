<?php

namespace App\Support;

use App\Models\AuditLog;

/**
 * Records who accessed, created, modified, or deleted personal and
 * sensitive personal information, and when. Every write path is
 * fail-safe: an audit failure must never break the action being audited,
 * so errors are swallowed after being reported to the log file.
 */
class AuditTrail
{
    public static function record(
        string $action,
        ?string $subjectType = null,
        ?int $subjectId = null,
        ?string $description = null,
        ?array $details = null,
    ): void {
        self::write(false, $action, $subjectType, $subjectId, $description, $details);
    }

    /**
     * Record an entry about one school's account, stamped with that school
     * rather than the browser's session.
     *
     * The session says who is at the keyboard, not whose account is named: an
     * account request filed from a browser still signed in at another school,
     * the System Admin creating a school's account, or a failed sign-in typed
     * under somebody else's leftover session would otherwise land in the wrong
     * School Admin's audit trail, naming an account of a school it must not
     * see. Null means the entry belongs to no school (only the System Admin
     * reads it).
     */
    public static function recordForSchool(
        ?int $institutionId,
        string $action,
        ?string $subjectType = null,
        ?int $subjectId = null,
        ?string $description = null,
        ?array $details = null,
    ): void {
        self::write($institutionId !== null && $institutionId > 0 ? $institutionId : null, $action, $subjectType, $subjectId, $description, $details);
    }

    /** @param  int|null|false  $institutionId  false: the session's school */
    private static function write(
        int|null|false $institutionId,
        string $action,
        ?string $subjectType,
        ?int $subjectId,
        ?string $description,
        ?array $details,
    ): void {
        try {
            if (! SchemaCache::hasTable('audit_logs')) {
                return;
            }

            $request = request();
            $session = $request?->hasSession() ? $request->session() : null;

            AuditLog::create([
                'actor_name' => $session?->get('active_name'),
                'actor_username' => $session?->get('active_username'),
                'actor_role' => $session?->get('active_role', 'guest'),
                'institution_id' => $institutionId === false ? $session?->get('active_institution_id') : $institutionId,
                'action' => $action,
                'subject_type' => $subjectType,
                'subject_id' => $subjectId,
                'description' => $description,
                'details' => $details ?: null,
                'http_method' => $request?->method(),
                'url' => $request ? substr($request->fullUrl(), 0, 2048) : null,
                'route_name' => $request?->route()?->getName(),
                'ip_address' => $request?->ip(),
                'created_at' => now(),
            ]);
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
