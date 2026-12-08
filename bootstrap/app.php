<?php

use App\Http\Middleware\AuditSensitiveAccess;
use App\Http\Middleware\EnsureActiveSession;
use App\Http\Middleware\FreshRequestState;
use App\Http\Middleware\IgnoreMalformedQuery;
use App\Http\Middleware\InstitutionScope;
use App\Http\Middleware\RestrictSchoolHeadWrites;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\SyncTeacherAssignment;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Session\TokenMismatchException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // First in, so nothing downstream reads a cache left over from the
        // previous request.
        $middleware->prepend(FreshRequestState::class);
        // A page filter given a list where one value belongs is ignored, not
        // fatal (ISO/IEC 25023 UEp-1-G, UserErrorProtectionTest).
        $middleware->append(IgnoreMalformedQuery::class);
        // Railway terminates TLS at its edge and forwards plain HTTP; trusting
        // its X-Forwarded-* headers is what makes asset() and route() emit
        // https:// rather than mixed-content http:// links.
        $middleware->trustProxies(at: '*');
        $middleware->append(SecurityHeaders::class);
        $middleware->appendToGroup('web', EnsureActiveSession::class);
        $middleware->appendToGroup('web', InstitutionScope::class);
        $middleware->appendToGroup('web', SyncTeacherAssignment::class);
        $middleware->appendToGroup('web', AuditSensitiveAccess::class);
        // Last, and after the audit: a School Head write that is about to be
        // refused is still an attempt worth recording before it is turned away.
        // AuditSensitiveAccess decides what to record here, on the way in, and
        // writes the row in terminate() once the response has been sent - so a
        // refused attempt is recorded exactly as before, without the reader
        // waiting on an INSERT before their page begins to render.
        $middleware->appendToGroup('web', RestrictSchoolHeadWrites::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->render(function (TokenMismatchException $e, Request $request) {
            return redirect()->route('login')
                ->with('error', 'Your session expired. Please log in again and re-submit the form.');
        });
    })->create();
