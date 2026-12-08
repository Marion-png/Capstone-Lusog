<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A page's filters each take one value — a school year, a grade, a section, a
 * status. A link that carries a list where one belongs (`?grade[]=7`, a
 * mistyped or edited address) is ignored, as any filter value the page does
 * not recognise is, so the page opens unfiltered instead of failing.
 *
 * Reading pages only: a form a user submits is checked by its own validation.
 */
class IgnoreMalformedQuery
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->isMethod('GET') || $request->isMethod('HEAD')) {
            $query = $request->query->all();
            $scalar = array_filter($query, fn (mixed $value): bool => $value === null || is_scalar($value));

            if (count($scalar) !== count($query)) {
                $request->query->replace($scalar);
            }
        }

        return $next($request);
    }
}
