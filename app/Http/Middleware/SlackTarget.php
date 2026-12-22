<?php

namespace App\Http\Middleware;

use App\Models\Company;
use App\Services\Slack\SlackAccess;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class SlackTarget
{
    public function __construct(private readonly SlackAccess $access) {}

    /** @param Closure(Request):Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        $company = $request->route('company');
        abort_unless($company instanceof Company && $this->access->isTarget($company), 404);
        $response = $next($request);
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }
}
