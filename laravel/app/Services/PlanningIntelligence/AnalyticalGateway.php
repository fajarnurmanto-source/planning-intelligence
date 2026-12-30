<?php

declare(strict_types=1);

namespace App\Services\PlanningIntelligence;

use RuntimeException;

final class AnalyticalGateway
{
    private const METHODS = [
        'SAR' => 'sar_native_result_binding',
        'SEM' => 'sem_native_result_binding_r1',
        'SDM' => 'sdm_native_result_binding',
        'GLOBAL' => 'global_moran_native_result_binding',
        'LOCAL' => 'local_moran_native_result_binding',
        'FDR' => 'fdr_native_result_binding',
    ];

    // The first two arguments are retained for the existing P3A caller ABI.
    // Neither executable nor script is invoked.
    public function __construct(string $legacyExecutable, string $legacyScript, private string $base, private string $engine) {}

    public static function read(string $path): array
    {
        if (!is_file($path) || filesize($path) > 80000000) {
            throw new RuntimeException('EVIDENCE_UNAVAILABLE');
        }
        $bytes = file_get_contents($path);
        if ($bytes === false) {
            throw new RuntimeException('EVIDENCE_UNAVAILABLE');
        }
        $data = json_decode(preg_replace('/^\xEF\xBB\xBF/', '', $bytes), true, 128, JSON_THROW_ON_ERROR);
        if (!is_array($data)) {
            throw new RuntimeException('INVALID_EVIDENCE');
        }
        return $data;
    }

    private function context(): array
    {
        $dir = $this->base.'/2H_R3E_20261225-091337-418';
        $summary = self::read($dir.'/SUMMARY.json');
        $transition = self::read($dir.'/TRANSITION.json');
        $tests = $summary['tests'] ?? [];
        if (($summary['status'] ?? null) !== 'R3E_SCOPED_PASS'
            || ($summary['passed'] ?? null) !== 32 || ($summary['expected'] ?? null) !== 32
            || !is_array($tests) || count($tests) !== 32 || in_array(false, array_map(fn ($v) => $v === true, $tests), true)
            || !empty($summary['error']) || ($summary['qualified_assertions_after'] ?? null) !== 4980
            || ($transition['qualified_assertions_after'] ?? null) !== 4980
            || ($transition['actual_inference'] ?? null) !== 'HOLD'
            || ($transition['production_admission'] ?? null) !== false) {
            throw new RuntimeException('CLOSURE_NOT_BOUND');
        }
        $sources = $transition['sources'] ?? null;
        if (!is_array($sources) || !$sources) {
            throw new RuntimeException('SOURCE_CHANGED');
        }
        $qualification = $this->base.'/2H_R3C_20261225-085402-792/QUALIFICATION.json';
        $resolved = realpath($qualification);
        $bound = null;
        foreach ($sources as $path => $sha) {
            if (!is_string($path) || !is_string($sha) || !preg_match('/^[a-f0-9]{64}$/D', $sha)
                || !is_file($path) || !hash_equals($sha, hash_file('sha256', $path))) {
                throw new RuntimeException('SOURCE_CHANGED');
            }
            if ($resolved !== false && realpath($path) === $resolved) {
                $bound = $sha;
            }
        }
        if ($bound === null || !hash_equals($bound, hash_file('sha256', $qualification))) {
            throw new RuntimeException('QUALIFICATION_CHANGED');
        }
        $q = self::read($qualification);
        if (!isset($q['cells'], $q['watches']) || !is_array($q['cells']) || !is_array($q['watches'])) {
            throw new RuntimeException('INVALID_QUALIFICATION');
        }
        return [$q, $bound];
    }

    private function registry(): array
    {
        // Archived byte identity of historical binding, NOT permission to execute a spatial estimator.
        // Compare every module with the snapshot's verified receipt hash before advertising availability.
        $hashes = [
            'SAR'=>'1e8103195398a841803666c0e8df6320e0d814aa4620112e86cd4dd3cdb9e0b6',
            'SEM'=>'047e90926d76da2a95ba64723717b28305f8d04021f2dc39932e26e395cf522a',
            'SDM'=>'4d7c3ae0b24d33b9319f7887bba3597d87f13c704509bdab967d73a851df57e2',
            'GLOBAL'=>'64527a7d33d5901d6d57d014a93fa9136f23cefc43cb61cd9cc29820e7f2b7d3',
            'LOCAL'=>'0df5d2d3f2e3c2e24ee39292ad609671b38642fa5212a2e1397b7db74f2d6da7',
            'FDR'=>'2268b9d41fdea4b550f9566af70cf997ead861d60d89aa539f20d225f153fdf7',
        ];
        $result = [];
        foreach (self::METHODS as $key => $module) {
            $path = $this->engine.'/'.$module.'.source.txt';
            if (!is_file($path) || !hash_equals($hashes[$key], hash_file('sha256', $path))) {
                throw new RuntimeException('BINDING_SOURCE_CHANGED');
            }
            $result[$key] = ['available'=>true, 'source_sha256'=>$hashes[$key], 'execution'=>'NOT_EXPOSED'];
        }
        return $result;
    }

    public static function fields(array $value, array $keys): bool
    {
        $actual = array_keys($value);
        sort($actual);
        sort($keys);
        return $actual === $keys;
    }

    public static function qualify(array $candidate, array $cells, array $watches): array
    {
        if (!self::fields($candidate, ['scope','model','dgp','n','distribution','topology','transformation','design','alpha','method'])) {
            throw new RuntimeException('INVALID_CANDIDATE');
        }
        foreach ($candidate as $v) {
            if (!(is_string($v) || is_int($v) || (is_float($v) && is_finite($v)))) {
                throw new RuntimeException('INVALID_CANDIDATE');
            }
        }
        $reasons = [];
        $key = fn ($c) => [$c['model'], $c['dgp'], $c['n'], $c['distribution']];
        foreach ([
            [$candidate['scope'] === 'SYNTHETIC','ACTUAL_SCOPE_NOT_ADMITTED'],
            [$candidate['topology'] === 'ROOK' && $candidate['transformation'] === 'ROW_STANDARDIZED','WEIGHTS_OUTSIDE_CALIBRATION'],
            [$candidate['design'] === 'R2_CALIBRATION_V1','DESIGN_NOT_BOUND'],
            [(is_float($candidate['alpha']) || is_int($candidate['alpha'])) && $candidate['alpha'] == .05,'ALPHA_OUTSIDE_CALIBRATION'],
            [$candidate['method'] === 'LU','METHOD_OUTSIDE_CALIBRATION'],
            [is_int($candidate['n']),'INVALID_SAMPLE_SIZE'],
        ] as [$ok, $reason]) {
            if (!$ok) { $reasons[] = $reason; }
        }
        // Python considers int and float equal, but not numeric strings.
        foreach ($cells as $cell) {
            if (!is_array($cell) || array_diff(['model','dgp','n','distribution','attempted','successful','parameters'],array_keys($cell)) || !is_array($cell['parameters'])) {
                throw new RuntimeException('INVALID_QUALIFICATION_CELL');
            }
            foreach ($cell['parameters'] as $param) {
                if (!is_array($param) || array_diff(['inference_complete','coefficient_valid','ci_valid','p_valid','coverage_wilson','truth','rejection_wilson'],array_keys($param))
                    || !is_numeric($param['coverage_wilson'][0]??null) || !is_numeric($param['rejection_wilson'][1]??null) || !is_numeric($param['truth'])) {
                    throw new RuntimeException('INVALID_QUALIFICATION_PARAMETER');
                }
            }
        }
        $matches = array_values(array_filter($cells, function ($row) use ($candidate, $key) {
            $a = $key($row); $b = $key($candidate);
            foreach ($a as $i => $v) {
                if ($v !== $b[$i] && !(is_numeric($v) && !is_string($v) && is_numeric($b[$i]) && !is_string($b[$i]) && $v == $b[$i])) {
                    return false;
                }
            }
            return true;
        }));
        $matched = null;
        if (count($matches) !== 1) {
            $reasons[] = 'NO_UNIQUE_CALIBRATION_CELL';
        } else {
            $matched = $matches[0];
            if (empty($matched['structural_truth_eligible'])) { $reasons[] = 'STRUCTURAL_TRUTH_NOT_ELIGIBLE'; }
            if ($matched['attempted'] !== 30 || $matched['successful'] !== 30) { $reasons[] = 'REPLICATION_OR_SUCCESS_INCOMPLETE'; }
            if (!$matched['parameters']) { $reasons[] = 'NO_PARAMETERS'; }
            foreach ($matched['parameters'] as $name => $p) {
                if (!$p['inference_complete'] || $p['coefficient_valid'] !== 30 || $p['ci_valid'] !== 30 || $p['p_valid'] !== 30) { $reasons[] = $name.':INFERENCE_INCOMPLETE'; }
                if ($p['coverage_wilson'][0] < .8) { $reasons[] = $name.':COVERAGE_LOWER_BOUND'; }
                if ($p['truth'] == 0 && $p['rejection_wilson'][1] > .20) { $reasons[] = $name.':NULL_SIZE_UPPER_BOUND'; }
            }
        }
        return ['screen'=>$reasons?'HOLD':'SCOPED_SCREEN_PASS','reasons'=>$reasons,'matched_cell'=>$matched?$key($matched):null,
            'statistical_watches'=>$candidate['model']==='SDM'?$watches:[], 'actual_inference'=>'HOLD','generalization'=>'PENDING',
            'inferential_calibration'=>'NOT_QUALIFIED','model_selection'=>'NOT_QUALIFIED','preferred_weights'=>'NOT_SELECTED','forecast'=>'NOT_QUALIFIED',
            'recommendation'=>'NOT_QUALIFIED','identity_admission'=>0,'numeric_admission'=>0,'production_admission'=>false,'causal_inference'=>false];
    }

    public function request(array $request): array
    {
        if (strlen(json_encode($request, JSON_THROW_ON_ERROR)) > 65536) {
            throw new RuntimeException('REQUEST_TOO_LARGE');
        }
        $action = $request['action'] ?? null;
        if (($request['schema'] ?? null) !== 'PI_ANALYTICAL_REQUEST_V1'
            || !self::fields($request, $action === 'qualify' ? ['schema','action','candidate'] : ['schema','action'])) {
            throw new RuntimeException('ANALYTICAL_GATEWAY_HOLD');
        }
        [$q, $sha] = $this->context();
        $result = match ($action) {
            'registry' => $this->registry(),
            'qualify' => self::qualify($request['candidate'], $q['cells'], $q['watches']),
            default => throw new RuntimeException('ANALYTICAL_GATEWAY_HOLD'),
        };
        return ['schema'=>'PI_ANALYTICAL_RESPONSE_V1','status'=>'OK','result'=>$result,'evidence_sha256'=>$sha,
            'actual_inference'=>'HOLD','production_admission'=>false,'numeric_admission'=>0,'identity_admission'=>0,
            'generalization'=>'PENDING','recommendation'=>'NOT_QUALIFIED'];
    }
}
