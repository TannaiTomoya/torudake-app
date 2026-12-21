<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\Company;
use App\Models\OfficeTask;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use PDOException;
use SensitiveParameter;

/** 修理受付の新着だけを受け取る。人のセッションや送信者指定の会社は使わない。 */
final class RepairIntake
{
    public function receive(#[SensitiveParameter] Request $request, bool $checkOnly): int
    {
        if (! $this->authenticated($request)) {
            return 401;
        }

        $startsAt = config('repair.starts_at');
        if (! is_int($startsAt) || $startsAt <= 0) {
            return 503;
        }

        if ($request->query->count() || $request->files->count() || $request->server->get('QUERY_STRING', '') !== '') {
            return 422;
        }

        // 入力の自動整形で不正な値を受け付けないよう、送信されたままの JSON を検査する。
        /** @var string $body */
        $body = $request->getContent();
        $mime = strtolower(trim(explode(';', (string) $request->headers->get('Content-Type'), 2)[0]));
        if ($checkOnly) {
            if ($request->request->count() || ($body !== '' && ($mime !== 'application/json' || json_decode($body, true, 4) !== []))) {
                return 422;
            }
            $event = null;
        } else {
            $event = $this->event($body, $startsAt);
            if ($mime !== 'application/json' || $event === null) {
                return 422;
            }
        }

        try {
            return DB::transaction(function () use ($event): int {
                $company = $this->lockedTarget();
                if ($company === null) {
                    return 503;
                }
                if ($event !== null) {
                    $this->register($company, $event['event_id'], $event['received_at']);
                }

                return 204;
            }, 3);
        } catch (PDOException) {
            // DB 障害時も SQL や受付の識別子を応答に含めない。送信側から同じ ID で再送できる。
            return 503;
        }
    }

    private function authenticated(#[SensitiveParameter] Request $request): bool
    {
        $digest = config('repair.digest');
        $headers = $request->headers->all('authorization');

        return is_string($digest) && preg_match('/\A[a-f0-9]{64}\z/', $digest) === 1
            && count($headers) === 1
            && preg_match('/\ABearer ([a-f0-9]{64})\z/', $headers[0] ?? '', $matches) === 1
            && hash_equals($digest, hash('sha256', $matches[1]));
    }

    /** @return array{event_id: string, received_at: int}|null */
    private function event(#[SensitiveParameter] string $body, int $startsAt): ?array
    {
        $data = json_decode($body, true, 4);
        // UUID と整数だけなので区切りは必ず2つ。json_decode が上書きする重複キーも拒む。
        if (! is_array($data) || count($data) !== 2 || substr_count($body, ':') !== 2) {
            return null;
        }

        $id = $data['event_id'] ?? null;
        $time = $data['received_at'] ?? null;
        if (! is_string($id) || ! preg_match('/\A[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}\z/', $id)
            || ! is_int($time) || $time < $startsAt || $time > now()->getTimestamp() + 300) {
            return null;
        }

        return ['event_id' => $id, 'received_at' => $time];
    }

    /** @return array{}|array{string, string} */
    public static function companyCandidates(): array
    {
        $candidates = config('repair.company_candidates');
        if (! is_array($candidates) || ! array_is_list($candidates) || count($candidates) !== 2) {
            return [];
        }
        foreach ($candidates as $digest) {
            if (! is_string($digest) || ! preg_match('/\A[a-f0-9]{64}\z/', $digest)) {
                return [];
            }
        }

        return $candidates[0] === $candidates[1] ? [] : [$candidates[0], $candidates[1]];
    }

    /** 通知から開く会社も、自動登録と同じ照合を通す。 */
    public function target(): ?Company
    {
        try {
            return DB::transaction(fn (): ?Company => $this->lockedTarget(), 3);
        } catch (PDOException) {
            return null;
        }
    }

    /** 移行後も毎回、登録先と指定会社の一致をロック中に確認する。 */
    private function lockedTarget(): ?Company
    {
        $targets = DB::table('repair_targets')->limit(2)->lockForUpdate()->get();
        if ($targets->count() !== 1 || (int) $targets[0]->id !== 1) {
            return null;
        }

        $digest = self::companyCandidates()[(int) $targets[0]->candidate_number - 1] ?? null;
        if ($digest === null) {
            return null;
        }

        return Company::query()->whereKey($targets[0]->company_id)->where('is_demo', false)
            ->whereRaw('SHA2(id, 256) = ?', [$digest])
            ->lockForUpdate()->first(['id']);
    }

    private function register(Company $company, string $eventId, int $receivedAt): void
    {
        // 対象の行のロックで同時の再送を直列化。削除済みのカードも重複に数える。
        if ($company->officeTasks()->withTrashed()->where('repair_event_id', $eventId)->exists()) {
            return;
        }

        $task = new OfficeTask;
        $task->repair_event_id = $eventId;
        $task->board = 'office';
        $task->kind = 'website';
        $task->status = 'todo';
        $task->title = 'HPから修理の相談 '.CarbonImmutable::createFromTimestamp($receivedAt, 'Asia/Tokyo')->format('Y年m月d日 H:i:s');
        $task->next_step = '見積担当者が受付内容を確認';
        $task->notes = "受付内容の確認は見積担当者専用です。\nhttps://tannai-estimate-app.vercel.app/estimates#inquiries";
        $company->officeTasks()->save($task);
        AuditLog::record(null, 'office_task.repair_intake', $task);
    }
}
