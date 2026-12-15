<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class VerifyPayrollToken
{
    /**
     * Reject the request unless it carries the payroll app's shared token in
     * the X-Payroll-Token header. Uses a timing-safe comparison, and refuses
     * every request while no token is configured.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $expected = (string) config('services.payroll.token');
        $provided = (string) $request->header('X-Payroll-Token', '');

        if ($expected === '' || ! hash_equals($expected, $provided)) {
            abort(Response::HTTP_UNAUTHORIZED, 'Invalid or missing payroll token.');
        }

        return $next($request);
    }
}
