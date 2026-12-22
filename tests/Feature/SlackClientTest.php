<?php

use App\Services\Slack\SlackClient;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    Http::preventStrayRequests();
    $this->client = app(SlackClient::class);
    $this->token = 'xoxb-'.bin2hex(random_bytes(12));
    $this->identity = ['team_id' => 'TTEST', 'bot_id' => 'BTEST', 'user_id' => 'UBOT'];
    $this->fileInfo = [
        'id' => 'FFILE',
        'user' => 'UPERSON',
        'user_team' => 'TTEST',
        'mode' => 'hosted',
        'is_external' => false,
        'size' => 100,
        'url_private_download' => 'https://files.slack.com/files-pri/TTEST-FFILE/download/test.pdf',
    ];
});

test('T69: Slackの接続確認は専用ボットの識別子だけを返す', function (): void {
    Http::fake([
        'https://slack.com/api/auth.test' => Http::response(
            ['ok' => true, 'user' => '架空の氏名'] + $this->identity,
            200,
            ['x-oauth-scopes' => 'im:history, files:read,chat:write'],
        ),
    ]);
    expect($this->client->identify($this->token))->toBe($this->identity);
    Http::assertSent(fn (Request $request) => $request->method() === 'POST'
        && $request->hasHeader('Authorization', 'Bearer '.$this->token));
});

test('T69: Slackの個人用トークンは接続先の確認にも送らない', function (): void {
    Http::fake();
    expect($this->client->identify('xoxp-personal'))->toBeNull();
    Http::assertNothingSent();
});

test('T69: Slackの識別子不備やスコープの過不足は接続を許可しない', function (array $invalid, array $headers): void {
    Http::fake(['*' => Http::response($invalid + ['ok' => true] + $this->identity, 200, $headers)]);
    expect($this->client->identify($this->token))->toBeNull();
})->with([
    '認証失敗' => [['ok' => false], ['x-oauth-scopes' => 'im:history,files:read,chat:write']],
    '組織なし' => [['team_id' => null], ['x-oauth-scopes' => 'im:history,files:read,chat:write']],
    '個人' => [['bot_id' => null], ['x-oauth-scopes' => 'im:history,files:read,chat:write']],
    '投稿者なし' => [['user_id' => ''], ['x-oauth-scopes' => 'im:history,files:read,chat:write']],
    '権限ヘッダなし' => [[], []],
    '権限過剰' => [[], ['x-oauth-scopes' => 'chat:write,files:read,im:history,channels:history']],
    '権限不足' => [[], ['x-oauth-scopes' => 'chat:write,im:history']],
]);

test('T69: Slack本人の写真とPDFだけを非公開の一時ファイルに保存する', function (string $type, string $mime): void {
    $bytes = $type === 'pdf' ? "%PDF-1.4\n1 0 obj\n<<>>\nendobj\n%%EOF\n" : UploadedFile::fake()->image("test.{$type}")->get();
    $file = $this->fileInfo;
    $file['size'] = strlen($bytes);
    if ($type === 'png') {
        unset($file['url_private_download']);
        $file['url_private'] = 'https://files.slack.com/files-pri/TTEST-FFILE-12ab/test.png';
    }
    $url = $file['url_private_download'] ?? $file['url_private'];
    $observed = [];
    Http::fake(function (Request $request, array $options) use (&$observed, $file, $bytes) {
        $observed[] = [$request->url(), $options['allow_redirects'], $options['stream'] ?? false, $request->hasHeader('Authorization', 'Bearer '.$this->token)];

        return count($observed) === 1 ? Http::response(['ok' => true, 'file' => $file]) : Http::response($bytes);
    });
    $result = $this->client->download($this->token, 'TTEST', 'UPERSON', 'FFILE');
    try {
        expect($observed)->toBe([
            ['https://slack.com/api/files.info?file=FFILE', false, false, true],
            [$url, false, true, true],
        ])->and($result)->toBeInstanceOf(UploadedFile::class)
            ->and($result->get())->toBe($bytes)
            ->and($result->getMimeType())->toBe($mime)
            ->and(fileperms($result->getPathname()) & 0077)->toBe(0);
    } finally {
        if ($result !== null) {
            unlink($result->getPathname());
        }
    }
})->with([
    ['jpeg', 'image/jpeg'], ['webp', 'image/webp'], ['png', 'image/png'], ['pdf', 'application/pdf'],
]);

test('T69: Slackで他人や別組織の添付・外部ファイル・不審なURLは取得しない', function (array $invalid): void {
    Http::fake(['*' => Http::response(['ok' => true, 'file' => $invalid + $this->fileInfo])]);

    expect($this->client->download($this->token, 'TTEST', 'UPERSON', 'FFILE'))->toBeNull();
    Http::assertSentCount(1);
})->with([
    '別のファイル' => [['id' => 'FOTHER']],
    '他人の添付' => [['user' => 'UOTHER']],
    '元の組織' => [['source_team' => 'TOTHER']],
    'ボット' => [['bot_id' => 'BOTHER']],
    '投稿者の組織' => [['user_team' => 'TOTHER']],
    'ファイルの組織' => [['team_id' => 'TOTHER']],
    '外部' => [['is_external' => true]],
    '外部参照' => [['mode' => 'external']],
    'アクセス不可' => [['file_access' => 'check_file_info']],
    '空' => [['size' => 0]],
    '容量超過' => [['size' => 10 * 1024 * 1024 + 1]],
    '認証情報' => [['url_private_download' => 'https://files.slack.com@invalid.test/files-pri/TTEST-FFILE/test.jpg']],
    '別のホスト' => [['url_private_download' => 'https://files.slack.com.invalid.test/files-pri/TTEST-FFILE/test.jpg']],
    '平文' => [['url_private_download' => 'http://files.slack.com/files-pri/TTEST-FFILE/test.jpg']],
    'URL組織違い' => [['url_private_download' => 'https://files.slack.com/files-pri/TOTHER-FFILE/test.jpg']],
    'URL添付違い' => [['url_private_download' => 'https://files.slack.com/files-pri/TTEST-FFILE2/test.jpg']],
    '親ディレクトリ' => [['url_private_download' => 'https://files.slack.com/files-pri/TTEST-FFILE/%2e%2e']],
]);

test('T69: Slackの添付取得は変換された応答・途中切れ・サイズ不一致・転送先を受け付けない', function (string $bytes, int $difference, int $status): void {
    $info = ['size' => strlen($bytes) + $difference, 'mimetype' => 'application/pdf'] + $this->fileInfo;
    Http::fakeSequence()
        ->push(['ok' => true, 'file' => $info])
        ->push($bytes, $status, ['Location' => 'https://invalid.test']);

    expect($this->client->download($this->token, 'TTEST', 'UPERSON', 'FFILE'))->toBeNull();
    Http::assertSentCount(2);
})->with([
    'HTML' => ['<html>login</html>', 0, 200],
    '破損PDF' => ["%PDF-1.4\n1 0 obj\n", 0, 200],
    '申告より小さい' => ["%PDF-1.4\n%%EOF\n", 1, 200],
    '申告より大きい' => ["%PDF-1.4\n%%EOF\n ", -1, 200],
    'リダイレクト' => ["%PDF-1.4\n%%EOF\n", 0, 302],
]);

test('T69: Slack通信の一時障害は再試行用の例外だけを返し、応答や秘密を流さない', function (int $status): void {
    Http::fake([
        'https://slack.com/api/files.info*' => Http::response(['ok' => true, 'file' => $this->fileInfo]),
        'https://files.slack.com/*' => $status === 0 ? Http::failedConnection($this->token) : Http::response($this->token, $status),
    ]);
    expect(fn () => $this->client->download($this->token, 'TTEST', 'UPERSON', 'FFILE'))
        ->toThrow(function (RuntimeException $error): void {
            expect($error->getMessage())->toBe('Slackから添付を取得できません。')
                ->and($error->getPrevious())->toBeNull();
        });
})->with([429, 503, 0]);

test('T69: Slackの返信はDMだけに送りリンクを展開しない', function (): void {
    Http::fake(['https://slack.com/api/chat.postMessage' => Http::response(['ok' => true])]);
    foreach (['CROOM', 'GROOM', 'UPERSON', 'D1,C2'] as $invalid) {
        expect(fn () => $this->client->reply($this->token, $invalid, '受付済み'))->toThrow(RuntimeException::class);
    }
    Http::assertNothingSent();
    $this->client->reply($this->token, 'D123', '受付済み');
    Http::assertSent(fn (Request $request) => $request->method() === 'POST'
        && $request['channel'] === 'D123' && $request['text'] === '受付済み'
        && $request['mrkdwn'] === false && $request['unfurl_links'] === false && $request['unfurl_media'] === false);
});

test('T69: SlackのAPI失敗を成功としない', function (): void {
    Http::fakeSequence()->push(['ok' => false, 'error' => 'invalid_auth'])->pushStatus(429);
    expect(fn () => $this->client->reply($this->token, 'D123', '受付済み'))->toThrow(RuntimeException::class)
        ->and(fn () => $this->client->identify($this->token))->toThrow(RuntimeException::class);
});
