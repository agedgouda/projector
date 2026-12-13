<?php

use App\Http\Controllers\Settings\IntegrationsController;
use App\Http\Controllers\Settings\PasskeyController;
use App\Http\Controllers\Settings\PasswordController;
use App\Http\Controllers\Settings\ProfileController;
use App\Http\Controllers\Settings\TwoFactorAuthenticationController;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

Route::middleware('auth')->group(function () {
    Route::redirect('settings', '/settings/profile');

    Route::get('settings/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('settings/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('settings/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');

    Route::get('settings/password', [PasswordController::class, 'edit'])->name('user-password.edit');

    Route::put('settings/password', [PasswordController::class, 'update'])
        ->middleware('throttle:6,1')
        ->name('user-password.update');

    Route::get('settings/appearance', function () {
        return Inertia::render('settings/Appearance');
    })->name('appearance.edit');

    Route::get('settings/two-factor', [TwoFactorAuthenticationController::class, 'show'])
        ->name('two-factor.show');

    Route::get('settings/passkeys', [PasskeyController::class, 'index'])
        ->middleware('password.confirm')
        ->name('passkeys.index');

    Route::get('settings/integrations', [IntegrationsController::class, 'edit'])->name('integrations.edit');
    Route::get('settings/integrations/google/connect', [IntegrationsController::class, 'connectGoogle'])->name('integrations.google.connect');
    Route::get('settings/integrations/google/callback', [IntegrationsController::class, 'googleCallback'])->name('integrations.google.callback');
    Route::delete('settings/integrations/google', [IntegrationsController::class, 'disconnectGoogle'])->name('integrations.google.disconnect');

    Route::get('settings/integrations/slack/connect', [IntegrationsController::class, 'connectSlack'])->name('integrations.slack.connect');
    Route::get('settings/integrations/slack/callback', [IntegrationsController::class, 'slackCallback'])->name('integrations.slack.callback');
    Route::delete('settings/integrations/slack/{identity}', [IntegrationsController::class, 'disconnectSlack'])->name('integrations.slack.disconnect');
});
