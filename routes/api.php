<?php

use App\Http\Controllers\RepairIntakeController;
use Illuminate\Support\Facades\Route;

// 見積側サーバー専用。Web セッションと会社画面の認証は使わない。
Route::post('intake/repair', RepairIntakeController::class)->name('intake.repair');
Route::post('intake/repair/check', RepairIntakeController::class)->name('intake.repair.check');
