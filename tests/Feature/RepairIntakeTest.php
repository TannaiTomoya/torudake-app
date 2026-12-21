<?php

use App\Enums\Role;
use App\Models\AuditLog;
use App\Models\Company;
use App\Models\OfficeTask;
use App\Services\OfficeTasks;
use App\Services\RepairIntake;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-21 08:17:00', 'UTC'));
    $this->intakeUrl = '/api/intake/repair';
    $this->checkUrl = $this->intakeUrl.'/check';
    $this->event = ['event_id' => (string) Str::uuid(), 'received_at' => now()->subMinutes(2)->timestamp];
    $token = bin2hex(random_bytes(32));
    $this->intakeHeaders = ['Authorization' => 'Bearer '.$token];
    $this->defaultStartsAt = config('repair.starts_at');
    config([
        'repair.digest' => hash('sha256', $token),
        'repair.starts_at' => now()->subHour()->timestamp,
        'repair.company_candidates' => [],
    ]);
});

function configureRepairCandidates(Company $first, ?Company $second = null): void
{
    config(['repair.company_candidates' => [
        hash('sha256', $first->id),
        hash('sha256', $second?->id ?? (string) Str::uuid()),
    ]]);
}

function setRepairTarget(Company $company): void
{
    configureRepairCandidates($company);
    DB::table('repair_targets')->insert(['id' => 1, 'candidate_number' => 1, 'company_id' => $company->id]);
}

test('T66: 受付は指定会社の社内共有に未担当のHP対応を1件だけ作り、原票や資格情報を返さない', function (): void {
    $other = Company::factory()->create();
    ['company' => $company, 'user' => $admin] = createCompanyWithMember(Role::Admin);
    setRepairTarget($company);

    $response = $this->postJson($this->intakeUrl, $this->event, $this->intakeHeaders)->assertNoContent();
    expect($response->headers->get('Cache-Control'))->toContain('no-store');
    $this->assertGuest();
    $task = OfficeTask::withTrashed()->sole();
    expect($task->company_id)->toBe($company->id)
        ->and($task->repair_event_id)->toBe($this->event['event_id'])
        ->and($task->toArray())->not->toHaveKey('repair_event_id')
        ->and($task->board)->toBe('office')->and($task->kind)->toBe('website')
        ->and($task->status)->toBe('todo')->and($task->version)->toBe(1)
        ->and($task->assignee)->toBeNull()->and($task->due_date)->toBeNull()
        ->and($task->title)->toBe('HPから修理の相談 2026年12月21日 17:15:00')
        ->and($task->notes)->toBe("受付内容の確認は見積担当者専用です。\nhttps://tannai-estimate-app.vercel.app/estimates#inquiries")
        ->and($task->next_step)->toBe('見積担当者が受付内容を確認')
        ->and($other->officeTasks()->exists())->toBeFalse()
        ->and($company->journalEntries()->exists())->toBeFalse();

    $audit = AuditLog::query()->sole();
    expect($audit->action)->toBe('office_task.repair_intake')
        ->and($audit->subject_id)->toBe($task->id)->and($audit->company_id)->toBe($company->id)
        ->and($audit->user_id)->toBeNull()->and($audit->before)->toBeNull()->and($audit->after)->toBeNull();

    $board = route('company.tasks', [$company, 'office']);
    $this->get($board, $this->intakeHeaders)->assertRedirect(route('login'));
    $this->actingAs($admin)->get($board)->assertOk()->assertSee($task->title)
        ->assertDontSee([$this->event['event_id'], $this->intakeHeaders['Authorization']]);
});

test('T66: 再送は担当者による変更を上書きせず、削除したカードを復活させない。別の受付は同時刻でも登録する', function (): void {
    ['company' => $company, 'user' => $editor] = createCompanyWithMember(Role::Editor);
    setRepairTarget($company);
    $post = fn (array $event) => $this->postJson($this->intakeUrl, $event, $this->intakeHeaders)->assertNoContent();
    $post($this->event);
    $post($this->event);
    $task = $company->officeTasks()->sole();
    $service = app(OfficeTasks::class);
    $this->actingAs($editor);
    $service->move($company, 'office', $task->id, 1, 'doing');
    $edited = $task->refresh()->getRawOriginal();
    $this->actingAsGuest();
    $post([...$this->event, 'received_at' => now()->timestamp]);
    expect($task->refresh()->getRawOriginal())->toBe($edited);

    $this->actingAs($editor);
    $service->remove($company, 'office', $task->id, 2);
    $this->actingAsGuest();
    $post($this->event);
    $this->assertSoftDeleted($task);
    expect(OfficeTask::withTrashed()->count())->toBe(1)
        ->and(AuditLog::query()->where('action', 'office_task.repair_intake')->count())->toBe(1);

    $otherId = (string) Str::uuid();
    $post([...$this->event, 'event_id' => $otherId]);
    expect($company->officeTasks()->sole()->repair_event_id)->toBe($otherId)
        ->and(OfficeTask::withTrashed()->count())->toBe(2);
});

test('T66: 確認専用の入口は利用可否だけを返し、タスクと監査記録を作らない', function (): void {
    setRepairTarget(Company::factory()->create());
    $response = $this->post($this->checkUrl, [], $this->intakeHeaders)->assertNoContent();
    expect($response->headers->get('Cache-Control'))->toContain('no-store');
    $this->postJson($this->checkUrl, $this->event, $this->intakeHeaders)->assertNoContent(422);
    $this->post($this->checkUrl.'?company_id=1', [], $this->intakeHeaders)->assertNoContent(422);
    $this->assertDatabaseCount('office_tasks', 0);
    $this->assertDatabaseCount('audit_logs', 0);
});

test('T66: 専用認証がなければログイン中の社員でも登録と接続確認は401', function (Role $role, bool $submitOnly): void {
    ['company' => $company, 'user' => $user] = createCompanyWithMember($role, $submitOnly);
    setRepairTarget($company);
    $this->actingAs($user);
    $this->postJson($this->intakeUrl, $this->event)->assertNoContent(401);
    $this->post($this->checkUrl)->assertNoContent(401);
    $this->assertDatabaseCount('office_tasks', 0);
    $this->assertDatabaseCount('audit_logs', 0);
})->with([
    [Role::Owner, false], [Role::Admin, false], [Role::Editor, false],
    [Role::Viewer, false], [Role::Approver, false], [Role::Editor, true],
]);

test('T66: 未認証・別の鍵・誤った認証形式・未設定は両方の入口で401。認証前は入力や接続先の情報を返さない', function (): void {
    $this->postJson($this->intakeUrl, ['company_id' => '不正'])->assertNoContent(401);
    $this->post($this->checkUrl)->assertNoContent(401);
    setRepairTarget(Company::factory()->create());
    $denied = function (array $headers): void {
        $this->postJson($this->intakeUrl, $this->event, $headers)->assertNoContent(401);
        $this->post($this->checkUrl, [], $headers)->assertNoContent(401);
    };
    $denied([]);
    $denied(['Authorization' => 'Bearer '.bin2hex(random_bytes(32))]);
    $denied(['Authorization' => str_replace('Bearer ', 'Basic ', $this->intakeHeaders['Authorization'])]);
    $request = Request::create($this->checkUrl, 'POST');
    $request->headers->set('Authorization', [$this->intakeHeaders['Authorization'], $this->intakeHeaders['Authorization']]);
    expect(app(RepairIntake::class)->receive($request, checkOnly: true))->toBe(401);
    config(['repair.digest' => '']);
    $denied($this->intakeHeaders);
    foreach ([str_repeat('f', 63), str_repeat('A', 64), str_repeat('z', 64)] as $invalid) {
        config(['repair.digest' => hash('sha256', $invalid)]);
        $denied(['Authorization' => 'Bearer '.$invalid]);
    }
    $this->assertDatabaseCount('office_tasks', 0);
    $this->assertDatabaseCount('audit_logs', 0);
});

test('T66: 接続先の指定がない場合やデモ会社は503。他の実会社に振り替えない', function (bool $demo): void {
    Company::factory()->create();
    if ($demo) {
        setRepairTarget(Company::factory()->demo()->create());
    }
    $this->post($this->checkUrl, [], $this->intakeHeaders)->assertNoContent(503);
    $this->postJson($this->intakeUrl, $this->event, $this->intakeHeaders)->assertNoContent(503);
    $this->assertDatabaseCount('office_tasks', 0);
    $this->assertDatabaseCount('audit_logs', 0);
})->with(['接続先なし' => [false], 'デモ会社' => [true]]);

test('T66: 指定外の設定行や複数の候補があるときは会社を選ばず503', function (bool $multiple): void {
    $second = Company::factory()->create();
    configureRepairCandidates($second);
    if ($multiple) {
        setRepairTarget(Company::factory()->create());
    }
    DB::table('repair_targets')->insert(['id' => 2, 'candidate_number' => 1, 'company_id' => $second->id]);
    $this->post($this->checkUrl, [], $this->intakeHeaders)->assertNoContent(503);
    $this->postJson($this->intakeUrl, $this->event, $this->intakeHeaders)->assertNoContent(503);
    $this->assertDatabaseCount('office_tasks', 0);
    $this->assertDatabaseCount('audit_logs', 0);
})->with(['指定外の行のみ' => [false], '2行' => [true]]);

test('T66: 移行後に接続先が同名の別会社に変わると登録・確認ともに503', function (): void {
    $target = Company::factory()->create();
    $other = Company::factory()->create(['name' => $target->name]);
    setRepairTarget($other);
    foreach ([null, $other] as $second) {
        configureRepairCandidates($target, $second);
        $this->post($this->checkUrl, [], $this->intakeHeaders)->assertNoContent(503);
        $this->postJson($this->intakeUrl, $this->event, $this->intakeHeaders)->assertNoContent(503);
    }
    $this->assertDatabaseCount('office_tasks', 0);
    $this->assertDatabaseCount('audit_logs', 0);
});

test('T66: 会社IDの照合値が未設定・不正なら移行・確認・登録の全てを拒む', function (): void {
    $migration = require database_path('migrations/2026_12_21_110000_create_repair_intake_tables.php');
    $company = Company::factory()->create();
    setRepairTarget($company);
    AuditLog::record(null, 'company.create', $company, after: ['name' => '丹内建機サービス', 'is_demo' => false]);
    $valid = hash('sha256', $company->id);
    $other = hash('sha256', (string) Str::uuid());
    foreach ([
        '', null, 123, $valid, [], [$valid], [$valid, $valid], [$valid, $other, $other],
        [1 => $other, 0 => $valid], ['a' => $valid, 'b' => $other], [$valid, null], [$valid, $company->id],
        [$valid, strtoupper($other)], [$valid, $other.' '],
    ] as $invalid) {
        config(['repair.company_candidates' => $invalid]);
        expect(RepairIntake::companyCandidates())->toBe([]);
        expect($migration->targetCompanyId())->toBeNull();
        $this->post($this->checkUrl, [], $this->intakeHeaders)->assertNoContent(503);
        $this->postJson($this->intakeUrl, $this->event, $this->intakeHeaders)->assertNoContent(503);
    }
    $this->assertDatabaseCount('office_tasks', 0);
    $this->assertDatabaseCount('audit_logs', 1);
    expect(AuditLog::query()->sole()->action)->toBe('company.create');
});

test('T66: 受付開始の1秒前までは拒否し開始時刻ちょうどから受け付ける', function (): void {
    $startsAt = CarbonImmutable::parse('2026-12-21 10:34:00', 'UTC');
    expect($this->defaultStartsAt)->toBe($startsAt->timestamp);
    $this->travelTo($startsAt->addMinutes(3));
    config(['repair.starts_at' => $this->defaultStartsAt]);
    setRepairTarget(Company::factory()->create());
    $submit = fn (int $time) => $this->postJson($this->intakeUrl, [...$this->event, 'received_at' => $time], $this->intakeHeaders);

    $submit($startsAt->timestamp - 1)->assertNoContent(422);
    $this->assertDatabaseCount('office_tasks', 0);
    $this->assertDatabaseCount('audit_logs', 0);
    $submit($startsAt->timestamp)->assertNoContent();
    expect(OfficeTask::query()->sole()->title)->toBe('HPから修理の相談 2026年12月21日 19:34:00');
});

test('T66: 受付下限が無効なら過去の受付を許可せず両方の入口で503', function (): void {
    setRepairTarget(Company::factory()->create());
    foreach ([null, (string) $this->defaultStartsAt, 0, -1] as $invalid) {
        config(['repair.starts_at' => $invalid]);
        $this->post($this->checkUrl, [], $this->intakeHeaders)->assertNoContent(503);
        $this->postJson($this->intakeUrl, $this->event, $this->intakeHeaders)->assertNoContent(503);
    }
    $this->assertDatabaseCount('office_tasks', 0);
    $this->assertDatabaseCount('audit_logs', 0);
});

test('T66: 会社・担当・種別・経理専用・原票・送信先などの指定を受け付けない', function (): void {
    setRepairTarget(Company::factory()->create());
    $other = Company::factory()->create();
    $extra = [
        'company_id' => $other->id, 'board' => 'accounting', 'status' => 'done', 'kind' => 'registration',
        'assignee' => '架空の担当', 'user_id' => 1, 'role' => 'owner', 'inquiry_id' => (string) Str::uuid(),
        'title' => '任意のタイトル', 'email' => 'example@example.org', 'message' => '架空の原票', 'amount' => 1234,
        'webhook' => 'https://example.org/', 'notes' => null,
    ];
    foreach ($extra as $key => $value) {
        $this->postJson($this->intakeUrl, $this->event + [$key => $value], $this->intakeHeaders)->assertNoContent(422);
    }
    $this->postJson($this->intakeUrl.'?company_id='.$other->id, $this->event, $this->intakeHeaders)->assertNoContent(422);
    $this->assertDatabaseCount('office_tasks', 0);
    $this->assertDatabaseCount('audit_logs', 0);
});

test('T66: 受付のJSONは小文字のUUIDv4と整数の受付秒だけ。形式違いは422', function (): void {
    setRepairTarget(Company::factory()->create());
    $bad = [[], ['received_at' => now()->timestamp], ['event_id' => $this->event['event_id']]];
    foreach (['不正', (string) Str::uuid7(), 'AAAAAAAA-AAAA-4AAA-8AAA-AAAAAAAAAAAA', null, []] as $id) {
        $bad[] = [...$this->event, 'event_id' => $id];
    }
    foreach ([(string) now()->timestamp, 0, -1, 1.5, true, null, now()->addMinutes(5)->addSecond()->timestamp] as $time) {
        $bad[] = [...$this->event, 'received_at' => $time];
    }
    foreach ($bad as $body) {
        $this->postJson($this->intakeUrl, $body, $this->intakeHeaders)->assertNoContent(422);
    }
    $duplicate = '{"received_at":0,'.substr(json_encode($this->event, JSON_THROW_ON_ERROR), 1);
    foreach (['{"event_id":', $duplicate] as $body) {
        $this->call('POST', $this->intakeUrl, [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_AUTHORIZATION' => $this->intakeHeaders['Authorization'],
        ], $body)->assertNoContent(422);
    }
    $this->postJson($this->intakeUrl, $this->event, $this->intakeHeaders + ['CONTENT_TYPE' => 'text/plain'])->assertNoContent(422);
    $this->post($this->intakeUrl, $this->event, $this->intakeHeaders)->assertNoContent(422);
    $this->assertDatabaseCount('office_tasks', 0);
    $this->assertDatabaseCount('audit_logs', 0);
});

test('T66: 連携の認証では一覧・詳細・更新・削除を行えない', function (): void {
    setRepairTarget(Company::factory()->create());
    $this->postJson($this->intakeUrl, $this->event, $this->intakeHeaders)->assertNoContent();
    $task = OfficeTask::query()->sole();
    $before = $task->getRawOriginal();
    foreach ([$this->intakeUrl, $this->checkUrl] as $url) {
        foreach (['GET', 'PUT', 'PATCH', 'DELETE'] as $method) {
            $this->json($method, $url, [], $this->intakeHeaders)->assertMethodNotAllowed()->assertDontSee($task->id);
        }
    }
    $this->getJson($this->intakeUrl.'/'.$task->id, $this->intakeHeaders)->assertNotFound()->assertDontSee($task->title);
    expect($task->refresh()->getRawOriginal())->toBe($before);
    $this->assertDatabaseCount('audit_logs', 1);
});

test('T66: 移行時は運営者による実会社の作成記録が1社分だけあるときに限って指定先を選ぶ', function (): void {
    $migration = require database_path('migrations/2026_12_21_110000_create_repair_intake_tables.php');
    $name = '丹内建機サービス';
    $this->artisan('torudake:create-company', ['name' => '別の会社'])->assertSuccessful();
    $renamed = Company::query()->sole();
    $renamed->forceFill(['name' => $name])->save();
    configureRepairCandidates($renamed);
    expect($migration->targetCompanyId())->toBeNull();

    $this->artisan('torudake:create-company', ['name' => $name])->assertSuccessful();
    $target = Company::query()->whereKeyNot($renamed->id)->sole();
    expect($migration->targetCompanyId())->toBeNull();
    configureRepairCandidates($renamed, $target);
    expect($migration->targetCompanyId())->toBe($target->id);

    $this->artisan('torudake:create-company', ['name' => $name])->assertSuccessful();
    expect($migration->targetCompanyId())->toBe($target->id);
    $second = Company::query()->whereNotIn('id', [$target->id, $renamed->id])->sole();
    configureRepairCandidates($target, $second);
    expect($migration->targetCompanyId())->toBeNull();
    expect($migration->pinTarget())->toBeNull();
    $this->assertDatabaseCount('repair_targets', 0);
    $this->post($this->checkUrl, [], $this->intakeHeaders)->assertNoContent(503);
    $this->postJson($this->intakeUrl, $this->event, $this->intakeHeaders)->assertNoContent(503);
    $this->assertDatabaseCount('office_tasks', 0);
});

test('T66: 移行時は担当者の操作、他社の作成記録、登録時または現在デモの会社、部分一致を無視する', function (): void {
    $migration = require database_path('migrations/2026_12_21_110000_create_repair_intake_tables.php');
    ['company' => $company, 'user' => $owner] = createCompanyWithMember();
    $other = Company::factory()->create();
    $demo = Company::factory()->demo()->create();
    configureRepairCandidates($company, $demo);
    $record = ['name' => '丹内建機サービス', 'is_demo' => false];
    AuditLog::record($owner, 'company.create', $company, after: $record);
    AuditLog::record(null, 'company.create', $other, after: $record, company: $company);
    AuditLog::record(null, 'company.update', $company, after: $record);
    AuditLog::record(null, 'company.create', $demo, after: $record);
    AuditLog::record(null, 'company.create', $company, after: [...$record, 'is_demo' => true]);
    AuditLog::record(null, 'company.create', $company, after: [...$record, 'name' => '丹内建機サービス別館']);
    $differentType = new OfficeTask;
    $differentType->id = $company->id;
    AuditLog::record(null, 'company.create', $differentType, after: $record, company: $company);
    expect($migration->targetCompanyId())->toBeNull();
    expect($migration->pinTarget())->toBeNull();
    $this->post($this->checkUrl, [], $this->intakeHeaders)->assertNoContent(503);
    $this->postJson($this->intakeUrl, $this->event, $this->intakeHeaders)->assertNoContent(503);
    $this->assertDatabaseCount('office_tasks', 0);
});

test('T66: 移行時に一致した候補の番号と会社を固定し、同じ登録名の候補外企業には送らない', function (int $number): void {
    $migration = require database_path('migrations/2026_12_21_110000_create_repair_intake_tables.php');
    $company = Company::factory()->create();
    $other = Company::factory()->create();
    $outside = Company::factory()->create();
    $record = ['name' => '有限会社丹内建機サービス', 'is_demo' => false];
    AuditLog::record(null, 'company.create', $outside, after: $record);
    $first = $number === 1 ? $company : $other;
    $second = $number === 1 ? $other : $company;
    configureRepairCandidates($first, $second);
    expect($migration->targetCompanyId())->toBeNull();
    AuditLog::record(null, 'company.create', $company, after: $record);
    $company->forceFill(['name' => '架空の改名後'])->save();
    expect($migration->targetCompanyId())->toBe($company->id);
    expect($migration->pinTarget())->toBe($number);
    $this->assertDatabaseHas('repair_targets', ['id' => 1, 'candidate_number' => $number, 'company_id' => $company->id]);
    $this->post($this->checkUrl, [], $this->intakeHeaders)->assertNoContent();
    $this->postJson($this->intakeUrl, $this->event, $this->intakeHeaders)->assertNoContent();
    expect(OfficeTask::query()->sole()->company_id)->toBe($company->id);
    configureRepairCandidates($second, $first);
    $this->post($this->checkUrl, [], $this->intakeHeaders)->assertNoContent(503);
    $this->postJson($this->intakeUrl, $this->event, $this->intakeHeaders)->assertNoContent(503);
    $this->assertDatabaseCount('office_tasks', 1);
})->with([1, 2]);
