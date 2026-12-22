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
        // 入力中に再認証が切れたPOSTは再送しない。戻り先にRefererを使わず設定画面を開く。
        if ($request->isMethod('POST') && $request->routeIs('company.slack.configure', 'company.slack.stop')
            && $response->isRedirect(route('password.confirm'))) {
            $request->session()->put('url.intended', route('company.slack.setup', $company));
            $request->session()->flash('status', $request->routeIs('company.slack.configure')
                ? '確認の期限が切れたため、接続情報は保存されていません。パスワード確認後にもう一度入力してください。'
                : '確認の期限が切れたため、Slack受付は停止していません。パスワード確認後に設定をご確認ください。');
        }
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }
}
