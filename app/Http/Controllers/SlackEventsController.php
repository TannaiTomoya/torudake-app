<?php

namespace App\Http\Controllers;

use App\Services\Slack\SlackIntake;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use SensitiveParameter;

final class SlackEventsController extends Controller
{
    public function __invoke(#[SensitiveParameter] Request $request, SlackIntake $intake): Response
    {
        try {
            $response = $intake->receive($request);
        } catch (\Throwable) {
            // 機密を含み得る例外や受信本文をログ・応答へ渡さず、Slackの再送対象にする。
            $response = response()->noContent(503);
        }
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }
}
