<?php

use App\Http\Controllers\Settings\AiSettingsController;
use App\Http\Controllers\Settings\PasswordController;
use App\Http\Controllers\Settings\ProfileController;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

Route::middleware('auth')->group(function () {
    Route::redirect('settings', 'settings/profile');

    Route::get('settings/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('settings/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('settings/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');
    // "Connect Telegram": Telegram login widget data → telegram_id of the current user.
    Route::post('settings/profile/telegram', [ProfileController::class, 'connectTelegram'])->name('profile.telegram.connect');

    Route::get('settings/password', [PasswordController::class, 'edit'])->name('password.edit');
    Route::put('settings/password', [PasswordController::class, 'update'])->name('password.update');

    Route::get('settings/appearance', function () {
        return Inertia::render('settings/appearance');
    })->name('appearance');

    // AI provider and API keys (Writing evaluation, test parser, Mock Bank import): the SuperAdmin only.
    Route::middleware('role:SuperAdmin')->group(function () {
        Route::get('settings/ai', [AiSettingsController::class, 'edit'])->name('ai-settings.edit');
        Route::put('settings/ai', [AiSettingsController::class, 'update'])->name('ai-settings.update');
        Route::post('settings/ai/test', [AiSettingsController::class, 'test'])->middleware('throttle:20,1')->name('ai-settings.test');
    });
});
