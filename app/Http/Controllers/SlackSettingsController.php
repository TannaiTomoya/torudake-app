<?php

namespace App\Http\Controllers;

use App\Models\Company;
use App\Services\Slack\SlackSettings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use SensitiveParameter;

final class SlackSettingsController extends Controller
{
    public function __construct(private readonly SlackSettings $settings) {}

    public function configure(#[SensitiveParameter] Request $request, Company $company): RedirectResponse
    {
        // 標準の入力再表示・クエリ文字列からの取得を避ける。
        $saved = $this->settings->configure($company,
            $this->field($request, 'app_id'), $this->field($request, 'signing_secret'), $this->field($request, 'bot_token'));

        return to_route('company.slack.setup', $company)->with('slack_message', $saved
            ? '接続情報を登録しました。Slackの受信URLを検証してください。'
            : '登録できませんでした。専用アプリのID・署名鍵・ボットトークンとワークスペースを確認してください。');
    }

    private function field(#[SensitiveParameter] Request $request, string $name): string
    {
        $value = $request->post($name);

        return is_string($value) ? trim($value) : '';
    }

    public function stop(Company $company): RedirectResponse
    {
        $this->settings->stop($company);
        session()->forget('slack_code');

        return to_route('company.slack.setup', $company)->with('slack_message', '会社のSlack受付を停止しました。');
    }

    public function issue(Company $company): RedirectResponse
    {
        $code = $this->settings->issue($company);
        $redirect = to_route('company.slack', $company);
        session()->forget('slack_code');

        return $code === null ? $redirect->with('slack_message', '接続状況を確認してください。') : $redirect->with('slack_code', Crypt::encryptString($code));
    }

    public function unlink(Company $company): RedirectResponse
    {
        $this->settings->unlink($company);
        session()->forget('slack_code');

        return to_route('company.slack', $company)->with('slack_message', '自分の連携を解除しました。');
    }
}
