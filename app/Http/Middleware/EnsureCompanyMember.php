<?php

namespace App\Http\Middleware;

use App\Models\Company;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureCompanyMember
{
    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $company = $request->route('company');

        if (! $company instanceof Company || $user === null || ! $user->can('member', $company)) {
            abort(404);
        }

        $membership = $user->activeMembershipFor($company);

        if ($membership !== null && $membership->submit_only) {
            $routeName = $request->route()?->getName();
            if (! in_array($routeName, ['company.submit', 'company.evidences.image', 'company.slack', 'company.slack.issue', 'company.slack.unlink', 'company.slack.setup', 'company.slack.configure', 'company.slack.stop'], true)) {
                abort(403);
            }
        }

        if ($request->hasSession()) {
            $request->session()->put(User::CURRENT_COMPANY_SESSION_KEY, $company->id);
        }

        return $next($request);
    }
}
