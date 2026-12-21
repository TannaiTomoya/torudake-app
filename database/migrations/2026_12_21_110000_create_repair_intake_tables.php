<?php

use App\Models\Company;
use App\Services\RepairIntake;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const REGISTERED_NAMES = [
        '丹内建機サービス', '有限会社丹内建機サービス', '㈲丹内建機サービス',
        '(有)丹内建機サービス', '（有）丹内建機サービス',
    ];

    public function up(): void
    {
        Schema::table('office_tasks', function (Blueprint $table): void {
            $table->uuid('repair_event_id')->nullable()->unique();
        });

        Schema::create('repair_targets', function (Blueprint $table): void {
            $table->unsignedTinyInteger('id')->primary();
            $table->unsignedTinyInteger('candidate_number');
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
        });

        $number = $this->pinTarget();
        if ($number !== null && app()->runningInConsole() && app()->environment('production')) {
            fwrite(STDOUT, "Repair intake candidate #{$number}\n");
        }
    }

    /** 候補番号だけを出力可能にする。記録・会社・設定が一致しない限り未接続のまま。 */
    public function pinTarget(): ?int
    {
        return DB::transaction(function (): ?int {
            $id = $this->targetCompanyId();
            if ($id === null) {
                return null;
            }
            $index = array_search(hash('sha256', $id), RepairIntake::companyCandidates(), true);
            if ($index === false) {
                return null;
            }
            DB::table('repair_targets')->insert(['id' => 1, 'candidate_number' => $index + 1, 'company_id' => $id]);

            return $index + 1;
        });
    }

    /** 指定IDと、運営者による登録時の社名・実会社の記録が一致する1社に限る。 */
    public function targetCompanyId(): ?string
    {
        $registrations = DB::table('audit_logs as logs')
            ->join('companies', 'companies.id', '=', 'logs.company_id')
            ->whereIn(DB::raw('SHA2(companies.id, 256)'), RepairIntake::companyCandidates())
            ->where('companies.is_demo', false)
            ->where('logs.action', 'company.create')
            ->whereNull('logs.user_id')
            ->where('logs.subject_type', Company::class)
            ->whereColumn('logs.subject_id', 'logs.company_id')
            ->lockForUpdate()
            ->get(['companies.id as company_id', 'logs.after']);

        $target = null;
        foreach ($registrations as $registration) {
            $data = json_decode((string) $registration->after, true);
            if (($data['is_demo'] ?? null) !== false || ! in_array($data['name'] ?? null, self::REGISTERED_NAMES, true)) {
                continue;
            }
            if ($target !== null && $target !== $registration->company_id) {
                return null;
            }
            $target = $registration->company_id;
        }

        return $target;
    }

    public function down(): void
    {
        Schema::dropIfExists('repair_targets');
        Schema::table('office_tasks', function (Blueprint $table): void {
            $table->dropUnique(['repair_event_id']);
            $table->dropColumn('repair_event_id');
        });
    }
};
