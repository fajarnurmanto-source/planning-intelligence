<?php
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\M12WorkspaceController;
Route::get('/pi/m12-workspace',M12WorkspaceController::class)
    ->middleware(['auth','pi.tenant','throttle:12,1,pi-m12-'])->name('pi.m12.workspace');
