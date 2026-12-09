<?php

use Illuminate\Support\Facades\Route;
use Modules\OpenCMU\Http\DispatchController;
use Modules\OpenCMU\Http\PilotApi;
use Modules\OpenCMU\Http\SessionController;

Route::post('/api/opencmu/v1/sessions', SessionController::class)
    ->middleware(['api', PilotApi::class])
    ->name('opencmu.sessions.store');

Route::get('/admin/opencmu/dispatch', DispatchController::class)
    ->middleware(['web', 'auth', 'ability:admin,admin-access'])
    ->name('opencmu.dispatch');
