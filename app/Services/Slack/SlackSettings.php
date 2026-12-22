<?php

namespace App\Services\Slack;

use App\Models\AuditLog;
use App\Models\Company;
use App\Models\SlackConnection;
use App\Models\SlackLink;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use SensitiveParameter;

final class SlackSettings
{
    public function __construct(private readonly SlackAccess $access, private readonly SlackClient $client) {}

    public function configure(Company $company, string $app, #[SensitiveParameter] string $secret, #[SensitiveParameter] string $token): bool
    {
        DB::transaction(fn () => $this->access->actor($company, true));
        if (! preg_match('/\AA[A-Z0-9]{2,39}\z/', $app) || ! preg_match('/\A[a-f0-9]{32}\z/', $secret) || strlen($token) > 512) {
            return false;
        }
        try {
            $identity = $this->client->identify($token);
        } catch (RuntimeException) {
            return false;
        }
        if (! $identity || ! $this->access->matches($identity['team_id'], $app)) {
            return false;
        }

        return DB::transaction(function () use ($company, $identity, $app, $secret, $token): bool {
            [$owner] = $this->access->actor($company, true);
            // 新しい接続IDを発行し、古いコードと処理待ちの提出を引き継がない。
            SlackConnection::query()->where('company_id', $company->id)->lockForUpdate()->first()?->delete();
            $connection = new SlackConnection;
            $connection->company_id = $company->id;
            $connection->team_id = $identity['team_id'];
            $connection->bot_user_id = $identity['user_id'];
            $connection->app_id = $app;
            $connection->signing_secret = $secret;
            $connection->bot_token = $token;
            $connection->save();
            AuditLog::record($owner, 'slack.configured', $connection);

            return true;
        });
    }

    public function stop(Company $company): void
    {
        DB::transaction(function () use ($company): void {
            [$owner] = $this->access->actor($company, true);
            $connection = SlackConnection::query()->where('company_id', $company->id)->lockForUpdate()->first();
            if ($connection) {
                AuditLog::record($owner, 'slack.stopped', $connection);
                $connection->delete();
            }
        });
    }

    public function issue(Company $company): ?string
    {
        return DB::transaction(function () use ($company): ?string {
            [$user,$membership] = $this->access->actor($company);
            $connection = $this->access->current();
            if (! $connection) {
                return null;
            }
            $link = SlackLink::query()->where('connection_id', $connection->id)->where('membership_id', $membership->id)
                ->lockForUpdate()->first() ?? new SlackLink;
            if ($link->slack_user_id !== null) {
                return null;
            }
            $code = 'SL-'.strtoupper(bin2hex(random_bytes(10)));
            $link->connection_id = $connection->id;
            $link->membership_id = $membership->id;
            $link->code_digest = hash('sha256', $code);
            $link->expires_at = now()->addMinutes(5);
            $link->save();
            AuditLog::record($user, 'slack.code_issued', $link, company: $company);

            return $code;
        });
    }

    public function unlink(Company $company): void
    {
        DB::transaction(function () use ($company): void {
            [$user,$membership] = $this->access->actor($company);
            $connection = $this->access->current();
            if (! $connection) {
                return;
            }
            $link = SlackLink::query()->where('connection_id', $connection->id)
                ->where('membership_id', $membership->id)->lockForUpdate()->first();
            if ($link) {
                $link->delete();
                AuditLog::record($user, 'slack.unlinked', $link, company: $company);
            }
        });
    }
}
