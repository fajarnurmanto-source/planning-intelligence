<?php
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\LegacyNativeController;
use App\Services\PlanningIntelligence\LegacyNativeBackend;

// Keep the former backend's routes off the live Laravel router until migration is approved.
if (config('pi_legacy.enabled', false) !== true) {
    return;
}
Route::middleware(['auth','pi.tenant','throttle:60,1'])->group(function(): void {
    foreach(LegacyNativeBackend::ENDPOINTS as [$method,$path,$action]){
        Route::match([$method],$path,[LegacyNativeController::class,'handle'])->defaults('legacy_action',$action)->name('pi.legacy.'.$action);
    }
});
