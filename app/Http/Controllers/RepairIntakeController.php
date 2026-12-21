<?php

namespace App\Http\Controllers;

use App\Services\RepairIntake;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use SensitiveParameter;

class RepairIntakeController extends Controller
{
    public function __invoke(#[SensitiveParameter] Request $request, RepairIntake $intake): Response
    {
        $status = $intake->receive($request, checkOnly: $request->routeIs('intake.repair.check'));

        $headers = ['Cache-Control' => 'no-store'];
        if ($status === 401) {
            $headers['WWW-Authenticate'] = 'Bearer';
        }

        return response()->noContent($status, $headers);
    }
}
