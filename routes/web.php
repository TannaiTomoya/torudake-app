<?php

use App\Http\Controllers\EvidenceImageController;
use App\Http\Controllers\HealthController;
use App\Http\Controllers\SecurityQuestionController;
use App\Http\Controllers\SlackSettingsController;
use App\Http\Controllers\TrainingDataExportController;
use App\Http\Controllers\TrialBalanceDownloadController;
use App\Http\Controllers\WorkbookDownloadController;
use App\Http\Middleware\SlackTarget;
use App\Models\User;
use App\Support\RepairWaitingLink;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Illuminate\View\View;

$dispatchAuthenticatedUser = function (User $user): RedirectResponse|View {
    if ($user->homeMembership() === null) {
        return view('dashboard');
    }

    return redirect()->to($user->homeUrl());
};

Route::get('repairs/waiting', fn (Request $request) => RepairWaitingLink::start($request))
    ->name('repairs.waiting');

Route::get('health', HealthController::class)->middleware('throttle:60,1')->name('health');

Route::get('/', function (Request $request) use ($dispatchAuthenticatedUser): RedirectResponse|View {
    $user = $request->user();

    if ($user === null) {
        return redirect()->route('login');
    }

    return $dispatchAuthenticatedUser($user);
})->middleware(['auth', 'verified', 'security-answer'])->name('home');

// ログインの2段階目（パスワードが合って、まだログインしていない人だけ）
Route::middleware('guest')->group(function (): void {
    Route::get('login/question', [SecurityQuestionController::class, 'show'])->name('security-question.show');
    Route::post('login/question', [SecurityQuestionController::class, 'store'])->middleware('throttle:security-question')->name('security-question.store');
});

// ログインしたまま「パスワードを決める」リンクを開いた人が、ログアウトしてその画面へ進む（#80）
Route::post('password-reset/switch', function (Request $request): RedirectResponse {
    $input = $request->validate(['token' => ['required', 'string', 'max:255'], 'email' => ['nullable', 'string', 'max:255']]);

    Auth::guard('web')->logout();
    $request->session()->invalidate();
    $request->session()->regenerateToken();

    return redirect()->route('password.reset', ['token' => $input['token'], 'email' => $input['email'] ?? null]);
})->middleware('auth')->name('password.reset.switch');

// はじめの1回だけ：秘密の質問の答えを決める（ホームの前）
Route::livewire('setup/security-answer', 'pages::setup.security-answer')->middleware(['auth', 'verified'])->name('security-answer.setup');

Route::middleware(['auth', 'verified', 'security-answer'])->group(function () use ($dispatchAuthenticatedUser): void {
    Route::get('dashboard', function (Request $request) use ($dispatchAuthenticatedUser): RedirectResponse|View {
        /** @var User $user */
        $user = $request->user();

        return RepairWaitingLink::consume($request) ?? $dispatchAuthenticatedUser($user);
    })->name('dashboard');
});

Route::middleware(['auth', 'verified', 'company', 'security-answer'])
    ->prefix('c/{company}')
    ->name('company.')
    ->scopeBindings()
    ->group(function (): void {
        Route::livewire('/', 'pages::company.home')->can('viewHome', 'company')->name('home');
        Route::livewire('submit', 'pages::company.submit')->can('viewSubmit', 'company')->name('submit');
        Route::middleware([SlackTarget::class, 'can:submit,company'])->group(function (): void {
            Route::livewire('slack', 'pages::company.slack')->name('slack');
            Route::post('slack/issue', [SlackSettingsController::class, 'issue'])->middleware('throttle:10,1')->name('slack.issue');
            Route::post('slack/unlink', [SlackSettingsController::class, 'unlink'])->name('slack.unlink');
            Route::middleware(['can:manageSlack,company', 'password.confirm'])->group(function (): void {
                Route::livewire('slack/setup', 'pages::company.slack-setup')->name('slack.setup');
                Route::post('slack/setup', [SlackSettingsController::class, 'configure'])->middleware('throttle:10,1')->name('slack.configure');
                Route::post('slack/stop', [SlackSettingsController::class, 'stop'])->name('slack.stop');
            });
        });
        Route::livewire('sources', 'pages::company.sources.index')->can('viewSources', 'company')->name('sources.index');
        Route::livewire('sources/{source}', 'pages::company.sources.show')->can('editDraft', 'company')->name('sources.show');
        Route::livewire('tasks/{board}', 'pages::company.tasks')
            ->whereIn('board', ['office', 'accounting'])->can('manageTasks', 'company')->name('tasks');
        Route::livewire('entries', 'pages::company.entries.index')->can('viewSources', 'company')->name('entries.index');
        Route::livewire('entries/{entry}', 'pages::company.entries.show')->can('viewSources', 'company')->name('entries.show');
        Route::livewire('owner', 'pages::company.owner')->can('viewOwner', 'company')->name('owner');
        Route::livewire('reports', 'pages::company.reports')->can('importReports', 'company')->name('reports');
        Route::livewire('balances', 'pages::company.balances')->can('enterBankBalance', 'company')->name('balances');
        Route::livewire('schedules', 'pages::company.schedules')->can('manageSchedules', 'company')->name('schedules');
        Route::livewire('cashflow', 'pages::company.cashflow')->can('viewCashFlow', 'company')->name('cashflow');
        Route::livewire('category-rules', 'pages::company.category-rules')->can('manageCategoryRules', 'company')->name('category-rules');
        Route::livewire('trial-balance', 'pages::company.trial-balance')->can('viewTrialBalance', 'company')->name('trial-balance');
        Route::livewire('opening', 'pages::company.opening')->can('enterOpeningEntry', 'company')->name('opening');
        Route::livewire('live', 'pages::company.live')->can('viewLive', 'company')->name('live');
        Route::livewire('ai', 'pages::company.ai')->can('viewAi', 'company')->name('ai');
        Route::livewire('settings', 'pages::company.settings')->can('manageSettings', 'company')->name('settings');

        Route::get('evidences/{evidence}/image', EvidenceImageController::class)->name('evidences.image');
        Route::get('workbook.xlsx', WorkbookDownloadController::class)->name('workbook');
        Route::get('trial-balance/{month}.xlsx', TrialBalanceDownloadController::class)->where('month', '\d{4}-(0[1-9]|1[0-2])')->name('trial-balance.xlsx');

        Route::get('exports/training-data.zip', TrainingDataExportController::class)->name('exports.training');
    });

require __DIR__.'/settings.php';
