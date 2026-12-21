<?php

namespace App\Support;

use App\Services\RepairIntake;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/** 通知から来たことだけを保持する。会社・権限・転送先は入力にもセッションにも持たせない。 */
final class RepairWaitingLink
{
    private const KEY = 'navigation.repair_waiting_at';

    public static function start(Request $request): RedirectResponse
    {
        $request->session()->put(self::KEY, now()->getTimestamp());

        return redirect()->route($request->user() === null ? 'login' : 'dashboard');
    }

    public static function pending(): bool
    {
        $at = session(self::KEY);
        $now = now()->getTimestamp();

        return is_int($at) && $at <= $now && $at > $now - 15 * 60;
    }

    /** dashboard の認証・メール確認・秘密の質問が済んでから、一度だけ振り分ける。 */
    public static function consume(Request $request): ?RedirectResponse
    {
        $pending = self::pending();
        $request->session()->forget(self::KEY);

        if (! $pending) {
            return null;
        }

        $company = app(RepairIntake::class)->target();
        abort_if($company === null, 503);
        abort_unless(Gate::allows('member', $company), 404);
        Gate::authorize('manageTasks', $company);

        return redirect()->route('company.tasks', [
            'company' => $company, 'board' => 'office', 'repairs' => 'waiting',
        ]);
    }
}
