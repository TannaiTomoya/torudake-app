<?php

namespace App\Services\Slack;

use App\Models\Company;
use App\Models\Membership;
use App\Models\SlackConnection;
use App\Models\SlackLink;
use App\Models\User;
use App\Services\RepairIntake;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

final class SlackAccess
{
    public function __construct(private readonly RepairIntake $target) {}

    public function isTarget(Company $company): bool
    {
        return $this->isDesignated($company) && $this->target->target()?->id === $company->id;
    }

    private function isDesignated(Company $company): bool
    {
        return hash_equals((string) config('slack.company_digest'), hash('sha256', $company->id));
    }

    public function matches(string $team, string $app): bool
    {
        return hash_equals((string) config('slack.team_digest'), hash('sha256', $team))
            && $this->matchesApp($app);
    }

    public function matchesApp(string $app): bool
    {
        return hash_equals((string) config('slack.app_digest'), hash('sha256', $app));
    }

    /** DBトランザクション内で指定先と接続世代を照合する。 */
    public function current(?string $id = null): ?SlackConnection
    {
        $company = $this->target->target();
        if (! $company || ! $this->isDesignated($company)) {
            return null;
        }
        $query = SlackConnection::query()->where('company_id', $company->id);
        if ($id !== null) {
            $query->whereKey($id);
        }
        $connection = $query->lockForUpdate()->first();

        return $connection && $this->matches($connection->team_id, $connection->app_id) ? $connection : null;
    }

    public static function revision(?SlackConnection $connection): string
    {
        return $connection ? hash('sha256', $connection->id) : '';
    }

    /**
     * 保存の有無と利用可否の差は、再認証した社長の設定画面だけに出す。
     *
     * @return array{stored:bool,connected:bool,revision:string,events_url:?string}
     */
    public function setupStatus(Company $company): array
    {
        return DB::transaction(function () use ($company): array {
            $this->actor($company, true);
            $current = $this->current();
            $stored = $current ?? SlackConnection::query()->where('company_id', $company->id)->lockForUpdate()->first();

            return [
                'stored' => $stored !== null,
                'connected' => $current !== null,
                'revision' => self::revision($stored),
                'events_url' => $current ? 'https://api.slack.com/apps/'.rawurlencode($current->app_id).'/event-subscriptions' : null,
            ];
        });
    }

    /** @return array{connected:bool,linked:bool,code:?string,app_id:?string,team_id:?string} */
    public function status(Company $company): array
    {
        return DB::transaction(function () use ($company): array {
            [, $member] = $this->actor($company);
            $current = $this->current();
            $linked = $current !== null && SlackLink::query()->where('connection_id', $current->id)
                ->where('membership_id', $member->id)->whereNotNull('slack_user_id')->exists();

            $encrypted = session('slack_code');
            $code = is_string($encrypted) ? Crypt::decryptString($encrypted) : null;
            if (! is_string($code) || ! $current || ! SlackLink::query()->where('connection_id', $current->id)
                ->where('membership_id', $member->id)->where('expires_at', '>', now())
                ->where('code_digest', hash('sha256', $code))->exists()) {
                $code = null;
            }

            return ['code' => $code, 'connected' => $current !== null, 'linked' => $linked, 'app_id' => $current?->app_id, 'team_id' => $current?->team_id];
        });
    }

    /** @return array{User,Membership} */
    public function actor(Company $company, bool $owner = false): array
    {
        abort_unless($this->isTarget($company), 404);
        $user = User::query()->whereKey(Auth::id())->lockForUpdate()->firstOrFail();
        $member = $user->memberships()->where('company_id', $company->id)->whereNull('disabled_at')->lockForUpdate()->firstOrFail();
        abort_unless($user->hasVerifiedEmail(), 403);
        Gate::forUser($user)->authorize($owner ? 'manageSlack' : 'submit', $company);
        if ($owner && now()->getTimestamp() - (int) session('auth.password_confirmed_at', 0) > (int) config('auth.password_timeout')) {
            abort(redirect()->guest(route('password.confirm')));
        }

        return [$user, $member];
    }

    /** DMの送信者と所属の照合。署名済みのイベント処理とキュー専用。 */
    public function submitter(SlackConnection $connection, SlackLink $link): ?User
    {
        if ($link->connection_id !== $connection->id) {
            return null;
        }
        $company = Company::query()->lockForUpdate()->findOrFail($connection->company_id);
        $member = $company->memberships()->whereKey($link->membership_id)->whereNull('disabled_at')->lockForUpdate()->first();
        if (! $member) {
            return null;
        }
        $user = User::query()->whereKey($member->user_id)->lockForUpdate()->first();

        return $user && $user->hasVerifiedEmail() && $user->can('submit', $company) ? $user : null;
    }
}
