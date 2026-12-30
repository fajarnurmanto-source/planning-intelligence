<?php
use Illuminate\Support\Facades\Route;
use Illuminate\Http\Request;
use App\Services\Pi\Development\M10Cp06Http;
foreach(['M10NativeTemporal','M10NativeProductQuery','M10Cp06Policy','M10Cp06Http'] as $class) require_once app_path('Services/Pi/Development/'.$class.'.php');
Route::get('/pi/m10-evaluation', function(Request $r){return M10Cp06Http::handle($r,'preview');})->name('pi.m10.evaluation.preview');
Route::get('/pi/m10-preview', function(Request $r){return M10Cp06Http::handle($r,'preview');});
