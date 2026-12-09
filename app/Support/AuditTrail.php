<?php

namespace App\Support;

use App\Models\AuditLog;
use Illuminate\Http\Request;

/**
 * Records who accessed, created, modified, or deleted personal and
 * sensitive personal information, and when. Every write path is
 * fail-safe: an audit failure must never break the action being audited,
 * so errors are swallowed after being reported to the log file.
 */
class AuditTrail
{
    /** The actor_role of an entry written by a command on the server. */
    public const CONSOLE_ROLE = 'console';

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
            $console = self::fromConsole($request, $session);

            AuditLog::create([
                'actor_name' => $console ? self::consoleActor() : $session?->get('active_name'),
                'actor_username' => $session?->get('active_username'),
                'actor_role' => $console ? self::CONSOLE_ROLE : $session?->get('active_role', 'guest'),
                'institution_id' => $institutionId === false ? $session?->get('active_institution_id') : $institutionId,
                'action' => $action,
                'subject_type' => $subjectType,
                'subject_id' => $subjectId,
                'description' => $description,
                'details' => $details ?: null,
                'http_method' => $console ? null : $request?->method(),
                'url' => ! $console && $request ? substr($request->fullUrl(), 0, 2048) : null,
                'route_name' => $request?->route()?->getName(),
                'ip_address' => $console ? null : $request?->ip(),
                'created_at' => now(),
            ]);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /**
     * A write made by a command on the server (a maintenance command, the
     * scheduler, the queue worker, tinker) has no signed-in user, and the
     * request it sees is a stand-in: GET http://localhost from 127.0.0.1.
     * Recorded as such it named nobody (SAc-1-G), so it is recorded under the
     * console role with the command's name, and without the stand-in's
     * method, address and IP, which describe no request anybody made.
     *
     * A page request is never one, even under PHPUnit, where the process is
     * a console too: it has a session or, at the least, a route.
     */
    private static function fromConsole(?Request $request, mixed $session): bool
    {
        return $session === null && $request?->route() === null && app()->runningInConsole();
    }

    /**
     * The command's name only, never its arguments: an argument can be a
     * password (accounts:create-school-admin) or a learner's name.
     */
    private static function consoleActor(): string
    {
        $argv = array_values(array_filter(
            array_map('strval', (array) ($_SERVER['argv'] ?? [])),
            fn (string $arg): bool => $arg !== '' && ! str_starts_with($arg, '-'),
        ));
        $script = basename($argv[0] ?? 'php');
        $command = $script === 'artisan' ? 'php artisan '.($argv[1] ?? '') : $script;

        return substr(trim('Server console: '.trim($command)), 0, 255);
    }
}
