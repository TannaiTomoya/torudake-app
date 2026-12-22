<?php

namespace App\Services;

use App\Enums\AiStatus;
use App\Enums\SourceKind;
use App\Enums\SourceStatus;
use App\Jobs\ProcessEvidenceWithAi;
use App\Models\AuditLog;
use App\Models\Company;
use App\Models\Evidence;
use App\Models\SourceRecord;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class SubmitEvidence
{
    public function __construct(private readonly EvidenceFileStorage $files) {}

    private const EXTENSIONS = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
        'application/pdf' => 'pdf',
    ];

    public function submit(Company $company, User $user, UploadedFile $file, ?string $note = null, ?string $batchId = null): SubmitResult
    {
        $mime = (string) $file->getMimeType();
        if (! isset(self::EXTENSIONS[$mime])) {
            throw ValidationException::withMessages(['photo' => '写真（JPEG・PNG・WebP）か PDF を送ってください。HEIC/HEIFは自動変換してから送ってください。']);
        }

        $path = $file->getRealPath();
        $sha256 = $path !== false ? hash_file('sha256', $path) : false;

        if ($sha256 === false) {
            throw new \RuntimeException('写真を読めませんでした。');
        }

        if ($company->evidences()->where('sha256', $sha256)->exists()) {
            return $this->duplicate($company, $user, $sha256);
        }

        $extension = self::EXTENSIONS[$mime];
        $fileName = Str::uuid7()->toString().'.'.$extension;
        $storageKey = $this->files->put($company, $file, $fileName);
        $disk = Storage::disk((string) config('torudake.evidence.disk'));

        try {
            $source = DB::transaction(function () use ($company, $user, $file, $note, $batchId, $sha256, $mime, $storageKey): SourceRecord {
                $evidence = new Evidence;
                $evidence->forceFill([
                    'company_id' => $company->id,
                    'storage_key' => $storageKey,
                    'sha256' => $sha256,
                    'mime' => $mime,
                    'size_bytes' => (int) $file->getSize(),
                    'uploaded_by' => $user->id,
                    'purge_after' => now()->addDays((int) config('torudake.evidence.retention_days')),
                ])->save();

                $source = new SourceRecord;
                $source->forceFill([
                    'company_id' => $company->id,
                    'kind' => SourceKind::Receipt,
                    'status' => SourceStatus::New,
                    'ai_status' => AiStatus::Waiting,
                    'ai_stage' => '受け取り',
                    'evidence_id' => $evidence->id,
                    'batch_id' => $batchId,
                    'note' => $note !== null && trim($note) !== '' ? trim($note) : null,
                    'submitted_by' => $user->id,
                ])->save();

                AuditLog::record(
                    user: $user,
                    action: 'evidence.submit',
                    subject: $source,
                    after: ['evidence_id' => $evidence->id, 'mime' => $mime, 'size_bytes' => $evidence->size_bytes],
                    company: $company,
                );

                return $source;
            });
        } catch (UniqueConstraintViolationException) {
            $disk->delete($storageKey);

            return $this->duplicate($company, $user, $sha256);
        } catch (Throwable $e) {
            $disk->delete($storageKey);

            throw $e;
        }

        // Slack等の外側の取引でカード作成が失敗したときは今回のファイルも戻す。
        // 本番のdatabaseキューは同じ接続を使い、取引の確定前に他のワーカーには見えない。
        if (DB::transactionLevel() > 0) {
            DB::afterRollBack(static fn () => $disk->delete($storageKey));
        }
        ProcessEvidenceWithAi::dispatch($source->id);

        return new SubmitResult(duplicate: false, source: $source, monthCount: $this->monthCount($company));
    }

    /**
     * 同じ写真がもう会社にあるときの結果。元の原資料は、この人が読めるときだけ返す（hash の一致だけで閲覧権限は増えない）。
     * 送るだけの人は自分が送ったものだけ。読めないときは source を null にし、日付・店名・ID を渡さない。
     */
    private function duplicate(Company $company, User $user, string $sha256): SubmitResult
    {
        $existing = $company->sourceRecords()
            ->whereHas('evidence', fn ($query) => $query->where('sha256', $sha256))
            ->first();

        $readable = $existing !== null && $user->can('viewSource', [$company, $existing->submitted_by]) ? $existing : null;

        return new SubmitResult(duplicate: true, source: $readable, monthCount: $this->monthCount($company));
    }

    private function monthCount(Company $company): int
    {
        return $company->sourceRecords()
            ->where('created_at', '>=', now()->startOfMonth())
            ->count();
    }
}
