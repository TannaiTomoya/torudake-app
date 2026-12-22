<?php

use App\Enums\Role;
use App\Models\SlackConnection;
use App\Models\SlackLink;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

function slackIntakeFixture(Role $role = Role::Editor, bool $submitOnly = false): void
{
    Storage::fake('evidence');
    ['company' => $company, 'user' => $user, 'membership' => $membership] = createCompanyWithMember($role, $submitOnly);
    config([
        'slack.company_digest' => hash('sha256', $company->id),
        'slack.app_digest' => hash('sha256', 'AEXAMPLE'),
        'slack.team_digest' => hash('sha256', 'TTEST'),
        'repair.company_candidates' => [hash('sha256', $company->id), hash('sha256', (string) Str::uuid())],
    ]);
    DB::table('repair_targets')->insert(['id' => 1, 'candidate_number' => 1, 'company_id' => $company->id]);

    $connection = new SlackConnection;
    $connection->forceFill([
        'company_id' => $company->id, 'app_id' => 'AEXAMPLE', 'team_id' => 'TTEST', 'bot_user_id' => 'UBOT',
        'signing_secret' => bin2hex(random_bytes(16)), 'bot_token' => 'xoxb-'.bin2hex(random_bytes(20)),
    ])->save();
    $link = new SlackLink;
    $link->forceFill([
        'connection_id' => $connection->id, 'membership_id' => $membership->id, 'slack_user_id' => 'UTEST',
    ])->save();

    test()->company = $company;
    test()->user = $user;
    test()->membership = $membership;
    test()->connection = $connection;
    test()->link = $link;
    test()->bytes = UploadedFile::fake()->image('sample.jpg', 400, 600)->get();
}

function slackIntakeEvent(array $message = [], array $envelope = []): array
{
    return $envelope + [
        'type' => 'event_callback', 'event_id' => 'EvEXAMPLE', 'event_time' => now()->timestamp,
        'team_id' => 'TTEST', 'api_app_id' => 'AEXAMPLE',
        'authorizations' => [['team_id' => 'TTEST', 'user_id' => 'UBOT', 'is_bot' => true]],
        'event' => $message + [
            'type' => 'message', 'channel' => 'DTEST', 'channel_type' => 'im', 'user' => 'UTEST',
            'ts' => now()->timestamp.'.000001', 'subtype' => 'file_share', 'files' => [['id' => 'FTEST']],
        ],
    ];
}

function slackIntakePost(array $payload, ?int $timestamp = null, ?string $signingKey = null, ?string $content = null): TestResponse
{
    $timestamp ??= now()->timestamp;
    $body = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    $signature = hash_hmac('sha256', "v0:{$timestamp}:{$body}", $signingKey ?? test()->connection->signing_secret);

    return test()->call('POST', '/api/slack/events', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_SLACK_REQUEST_TIMESTAMP' => (string) $timestamp,
        'HTTP_X_SLACK_SIGNATURE' => 'v0='.$signature,
    ], $content ?? $body);
}

function slackIntakeFake(): void
{
    Http::preventStrayRequests();
    Http::fake([
        'https://slack.com/api/files.info*' => function (Request $request) {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
            $id = $query['file'];

            return Http::response(['ok' => true, 'file' => [
                'id' => $id, 'user' => 'UTEST', 'user_team' => 'TTEST', 'mode' => 'hosted', 'is_external' => false,
                'size' => strlen(test()->bytes), 'url_private_download' => "https://files.slack.com/files-pri/TTEST-{$id}/download/sample",
            ]]);
        },
        'https://files.slack.com/files-pri/*' => fn () => Http::response(test()->bytes),
        'https://slack.com/api/chat.postMessage' => Http::response(['ok' => true]),
    ]);
}
