<?php
use Illuminate\Support\Facades\Artisan;
use App\Services\Pi\Development\M10NativeBatch;
Artisan::command('pi:m10-native-replay', function () {
    $base=storage_path('app/pi-m10');
    $out=$base.'/native-replay-'.bin2hex(random_bytes(8)).'.json';
    $result=M10NativeBatch::run($base.'/native-statistics-source.json',$base.'/temporal-source.json',$out);
    $result['output']=$out;
    $this->line(json_encode($result,JSON_THROW_ON_ERROR));
    return 0;
});

// M10 calibration: internal evidence generation only; no forecast admission.
Artisan::command('pi:m10-forecast-calibration', function () {
    $result=\App\Services\Pi\Development\M10NativeForecastCalibration::run(storage_path('app/pi-m10/temporal-source.json'));
    $this->line(json_encode($result,JSON_THROW_ON_ERROR|JSON_PRESERVE_ZERO_FRACTION));
    return 0;
});

// M10 actual-period comparison: read-only frozen candidate, no forecast promotion.
Artisan::command('pi:m10-forecast-2026-evaluate', function () {
    $base=storage_path('app/pi-m10');
    $result=\App\Services\Pi\Development\M10NativeForecastActualValidation::run($base.'/forecast-calibration-2026.json',$base.'/temporal-source.json',$base.'/forecast-actual-2026-source.json');
    $this->line(json_encode($result,JSON_THROW_ON_ERROR|JSON_PRESERVE_ZERO_FRACTION));
    return 0;
});

// M10 actual district-area SAE diagnostic, never an admitted canonical estimate.
Artisan::command('pi:m10-sae-actual-validation', function () {
    $result=\App\Services\Pi\Development\M10NativeSaeActualValidation::run(storage_path('app/pi-m10/sae-actual-source.json'));
    $this->line(json_encode($result,JSON_THROW_ON_ERROR|JSON_PRESERVE_ZERO_FRACTION));
    return 0;
});

// Complete 38-province observed frame, with held-area diagnostic (not national district coverage).
Artisan::command('pi:m10-sae-province-frame', function () {
    $result=\App\Services\Pi\Development\M10NativeSaeProvinceFrame::run(storage_path('app/pi-m10/sae-province-frame-source.json'));
    $this->line(json_encode($result,JSON_THROW_ON_ERROR|JSON_PRESERVE_ZERO_FRACTION));
    return 0;
});

// Expanded actual coverage; frozen forecasts only, no production admission.
Artisan::command('pi:m10-forecast-actual-coverage', function () {
    $base=storage_path('app/pi-m10');
    $result=\App\Services\Pi\Development\M10NativeForecastActualCoverage::run($base.'/forecast-calibration-2026.json',$base.'/temporal-source.json',$base.'/forecast-actual-2026-evaluation.json',$base.'/forecast-actual-coverage-source.json');
    $this->line(json_encode($result,JSON_THROW_ON_ERROR|JSON_PRESERVE_ZERO_FRACTION));
    return 0;
});

// Exploratory spatial evidence, not admitted identity or inference.
Artisan::command('pi:m10-local-moran-actual {--source-dir=}', function () {
    $dir=(string)$this->option('source-dir');
    if($dir==='') throw new \RuntimeException('SOURCE_DIRECTORY_REQUIRED');
    $r=\App\Services\Pi\Development\M10NativeLocalMoran::run(storage_path('app/pi-m10/forecast-actual-coverage.json'),$dir);
    $this->line(json_encode($r,JSON_THROW_ON_ERROR|JSON_PRESERVE_ZERO_FRACTION));
    return 0;
});
