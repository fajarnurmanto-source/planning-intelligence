<?php

namespace App\Services\Pi\Taxonomy;

use JsonException;
use RuntimeException;

/**
 * Read-only affairs-first classifier; contains no network, database, promotion or legal verdict.
 */
final class AffairFirstNomenclature
{
    public function __construct(private readonly string $path) {}

    /** @return array<string, mixed> */
    public function catalogue(): array
    {
        $data = $this->load();
        return [
            'schema' => 'PI_AFFAIRS_CATALOGUE_V1',
            'affairs' => $data['affairs'],
            'nomenclature' => $data['nomenclature'],
            'sources' => $data['sources'],
            'coverage' => [
                'concurrent_affair_categories' => 32,
                'local_observations' => count($data['nomenclature']),
                'national_master_codes_verified' => 0,
                'national_nomenclature_complete' => false,
            ],
            'gates' => $data['gates'],
        ];
    }

    /** @return array<string, mixed> */
    public function classify(string $code, int $year): array
    {
        if (! preg_match('/\A\d{1,2}(?:\.\d{1,4}){1,5}\z/', $code)
            || $year < 2000 || $year > 2100) {
            throw new RuntimeException('INVALID_CODE_OR_YEAR');
        }
        $data = $this->load();
        // Resolve temporal scope before selecting a record. Registry order is
        // not evidence of precedence or of a legal amendment.
        $exactRows=[];$prefixRows=[];
        foreach ($data['nomenclature'] as $item) {
            if ($item['code'] === $code) $exactRows[]=$item;
            elseif (str_starts_with($code,$item['code'].'.')) $prefixRows[]=$item;
        }
        $pool=$exactRows ?: $prefixRows;
        $matchType=$exactRows?'EXACT':($prefixRows?'PREFIX':'NONE');
        $sameYear=array_values(array_filter($pool,static fn($item)=>$item['year']===$year));
        if ($matchType==='PREFIX' && $sameYear) {
            $length=max(array_map(static fn($item)=>strlen($item['code']),$sameYear));
            $sameYear=array_values(array_filter($sameYear,static fn($item)=>strlen($item['code'])===$length));
        }
        $sort=static function(array $a,array $b):int {
            return [$a['year'],$a['version'],$a['code']] <=> [$b['year'],$b['version'],$b['code']];
        };
        usort($sameYear,$sort);usort($pool,$sort);
        $match=count($sameYear)===1?$sameYear[0]:null;
        $status= !$pool?'ABSTAIN_UNMAPPED':(!$sameYear?'YEAR_SCOPE_REVIEW_REQUIRED':
            (count($sameYear)>1?'VERSION_SCOPE_REVIEW_REQUIRED':
            ($matchType==='PREFIX'?'PARENT_PREFIX_CANDIDATE':
            ($match['status']==='PREFIX_DERIVED_REVIEW_REQUIRED'?'PREFIX_DERIVED_REVIEW_REQUIRED':'EXACT_LOCAL_OBSERVATION'))));
        $sectoral = [];
        if ($match !== null) {
            foreach ($data['sectoral_triggers'] as $trigger) {
                if ($trigger['affair_id'] === $match['affair_id']
                    && ($code === $trigger['code_prefix']
                        || str_starts_with($code, $trigger['code_prefix'].'.'))) {
                    $sectoral[] = $trigger;
                }
            }
        }

        return [
            'schema' => 'PI_AFFAIR_FIRST_CLASSIFICATION_V1',
            'code' => $code, 'document_year' => $year, 'status' => $status,
            'match_type' => $matchType,
            'same_year_candidates' => $sameYear,
            'other_year_observations' => array_values(array_filter($pool,static fn($item)=>$item['year']!==$year)),
            'match' => $match, 'sectoral_discovery_candidates' => $sectoral,
            'national_master_verified' => false, 'authority' => 'NOT_ASSESSED',
            'legal_applicability' => 'NOT_ASSESSED', 'production_admission' => 'DENIED',
        ];
    }

    /**
     * Compare observations in the same local registry scope, not legal identities.
     * A repeated code or label alone cannot establish a continuing program.
     * Registry observations are not a national master or indicator evidence.
     */
    public function comparePeriods(string $sourceCode, int $sourceYear, string $targetCode, int $targetYear, ?string $asOf = null): array
    {
        $source = $this->classify($sourceCode, $sourceYear);
        $target = $this->classify($targetCode, $targetYear);
        $status = 'ABSTAIN_MISSING_COMPARISON_VERSION';
        $reason = 'An exact local observation is required for both requested years; a prefix or historical observation is insufficient.';
        $signals = [];
        if ($targetYear <= $sourceYear) {
            $status = 'ABSTAIN_INVALID_FORWARD_PERIOD';
            $reason = 'The planning target must follow the reference period.';
        } elseif (in_array('VERSION_SCOPE_REVIEW_REQUIRED', [$source['status'], $target['status']], true)) {
            $status = 'ABSTAIN_AMBIGUOUS_COMPARISON_VERSION';
            $reason = 'Multiple observations in a requested year require an explicit source/version decision.';
        } elseif ($source['status'] === 'EXACT_LOCAL_OBSERVATION' && $target['status'] === 'EXACT_LOCAL_OBSERVATION') {
            $a = $source['match'];
            $b = $target['match'];
            $normalize = static fn(string $v): string => mb_strtolower(trim(preg_replace('/\s+/u', ' ', $v) ?? ''));
            $signals = [
                'same_code' => $sourceCode === $targetCode,
                'same_normalized_label' => $normalize($a['label']) === $normalize($b['label']),
                'same_affair' => $a['affair_id'] === $b['affair_id'],
                'same_level' => $a['level'] === $b['level'],
                'same_parent_code' => ($a['parent_code'] ?? null) === ($b['parent_code'] ?? null),
                'source_bytes_pinned' => is_string($a['sha256'] ?? null) && preg_match('/\A[a-fA-F0-9]{64}\z/D', $a['sha256']) === 1,
                'target_bytes_pinned' => is_string($b['sha256'] ?? null) && preg_match('/\A[a-fA-F0-9]{64}\z/D', $b['sha256']) === 1,
            ];
            if (!$signals['same_affair'] || !$signals['same_level']) {
                $status = 'ABSTAIN_STRUCTURAL_SCOPE_DIFFERENCE';
                $reason = 'Different affairs or hierarchy levels cannot be assumed to represent the same planning object.';
            } else {
                $status = 'CANDIDATE_REVIEW_REQUIRED';
                $reason = 'Local documentary observations exist in both periods. Check substantive scope, official version lineage, jurisdiction, operational indicator definitions and applicable authority before any continuity or equivalence decision.';
            }
        }
        return [
            'schema' => 'PI_LOCAL_NOMENCLATURE_CONTINUITY_CANDIDATE_V1',
            'scope' => 'SAME_LOCAL_REGISTRY_ONLY_NOT_NATIONAL_MASTER',
            'status' => $status,
            'reference_year' => $sourceYear,
            'reference_code' => $sourceCode,
            'comparison_year' => $targetYear,
            'comparison_code' => $targetCode,
            'source' => $source,
            'target' => $target,
            'signals' => $signals,
            'planning_document_evidence' => $this->planningEvidence($sourceCode, $sourceYear, $targetCode, $targetYear, $asOf),
            'reason' => $reason,
            'equivalence_asserted' => false,
            'continuity_asserted' => false,
            'national_master_verified' => false,
            'legal_applicability' => 'NOT_ASSESSED',
            'numeric_comparison' => 'BLOCKED',
            'production_admission' => 'DENIED',
        ];
    }

    /**
     * A multi-year planning table is evidence of stated intention only.
     * Never substitute it for an annual nomenclature observation or a realised result.
     */
    private function planningEvidence(string $sourceCode, int $sourceYear, string $targetCode, int $targetYear, ?string $asOf): array
    {
        $result = [
            'status' => 'ABSTAIN_NO_SCOPED_PLANNING_OBSERVATION',
            'as_of' => $asOf,
            'observations' => [],
            'actual_results_asserted' => false,
            'annual_plan_adoption_asserted' => false,
            'numeric_comparison' => 'BLOCKED',
        ];
        if ($asOf === null || !$this->validDate($asOf) || $targetYear <= $sourceYear || $sourceCode !== $targetCode) {
            return $result;
        }
        foreach ($this->load()['planning_observations'] ?? [] as $row) {
            if ($row['code'] !== $sourceCode || $row['observed_on'] > $asOf) {
                continue;
            }
            $periods = array_column($row['periods'], null, 'year');
            if (!isset($periods[$sourceYear], $periods[$targetYear])) {
                continue;
            }
            $row['periods'] = [$periods[$sourceYear], $periods[$targetYear]];
            $result['observations'][] = $row;
        }
        if (count($result['observations']) === 1) {
            $result['status'] = 'PLANNED_CONTINUATION_OBSERVED_REVIEW_REQUIRED';
        } elseif (count($result['observations']) > 1) {
            $result['status'] = 'PLANNING_ARTIFACT_VERSION_REVIEW_REQUIRED';
        }
        return $result;
    }

    private function validDate(string $value): bool
    {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        return $date !== false && $date->format('Y-m-d') === $value;
    }

    /**
     * Future batches are validated and reported, never persisted or promoted.
     * @param list<array<string, mixed>> $batch
     * @return array<string, mixed>
     */
    public function stageBatch(array $batch): array
    {
        $data = $this->load();
        $known = [];
        foreach ($data['nomenclature'] as $item) {
            $known[$item['version'].'|'.$item['year'].'|'.$item['code']] = true;
        }
        $results = [];
        foreach ($batch as $candidate) {
            if (! is_array($candidate)
                || ! is_string($candidate['code'] ?? null)
                || ! preg_match('/\A\d{1,2}(?:\.\d{1,4}){1,5}\z/', $candidate['code'])
                || ! is_string($candidate['label'] ?? null) || trim($candidate['label']) === ''
                || ! is_string($candidate['version'] ?? null) || trim($candidate['version']) === ''
                || ! is_int($candidate['year'] ?? null) || $candidate['year'] < 2000 || $candidate['year'] > 2100
                || ! is_string($candidate['locator'] ?? null) || trim($candidate['locator']) === ''
                || ! $this->safeSource($candidate['source_url'] ?? null)) {
                throw new RuntimeException('NOMENCLATURE_BATCH_INVALID');
            }
            $key = $candidate['version'].'|'.$candidate['year'].'|'.$candidate['code'];
            $results[] = [
                'code' => $candidate['code'],
                'status' => isset($known[$key]) ? 'COLLISION_REVIEW_REQUIRED' : 'STAGED_UNVERIFIED',
                'source_url' => $candidate['source_url'],
                'locator' => $candidate['locator'],
            ];
            $known[$key] = true;
        }

        return [
            'schema' => 'PI_NOMENCLATURE_STAGING_V1', 'entries' => $results,
            'persisted' => false, 'promoted' => false,
            'national_master_verified' => false, 'production_admission' => 'DENIED',
        ];
    }

    /** @return array<string, mixed> */
    private function load(): array
    {
        if (! is_file($this->path) || ! is_readable($this->path)
            || filesize($this->path) > 512 * 1024) {
            throw new RuntimeException('AFFAIRS_SOURCE_UNAVAILABLE');
        }
        try {
            $data = json_decode((string) file_get_contents($this->path), true, 128, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new RuntimeException('AFFAIRS_INVALID_JSON', 0, $e);
        }
        if (! is_array($data)
            || ($data['schema'] ?? null) !== 'PI_AFFAIR_FIRST_NOMENCLATURE_SEED_V1'
            || ! is_array($data['affairs'] ?? null) || count($data['affairs']) !== 32
            || ! is_array($data['nomenclature'] ?? null)
            || ! is_array($data['sectoral_triggers'] ?? null)
            || ! is_array($data['gates'] ?? null)) {
            throw new RuntimeException('AFFAIRS_SCHEMA_INVALID');
        }
        $groups = array_count_values(array_column($data['affairs'], 'group'));
        if (($groups['BASIC'] ?? 0) !== 6 || ($groups['NON_BASIC'] ?? 0) !== 18
            || ($groups['OPTIONAL'] ?? 0) !== 8) {
            throw new RuntimeException('AFFAIRS_CATEGORY_COUNTS_INVALID');
        }
        $ids = [];
        foreach ($data['affairs'] as $item) {
            if (! is_string($item['id'] ?? null) || isset($ids[$item['id']])
                || ! is_string($item['provision'] ?? null)
                || ! $this->safeSource($item['source_url'] ?? null)) {
                throw new RuntimeException('AFFAIRS_ENTRY_INVALID');
            }
            $ids[$item['id']] = true;
        }
        $seen = [];
        foreach ($data['nomenclature'] as $item) {
            $key = ($item['version'] ?? '').'|'.($item['year'] ?? '').'|'.($item['code'] ?? '');
            if (! isset($ids[$item['affair_id'] ?? '']) || isset($seen[$key])
                || ! is_int($item['year'] ?? null)
                || ! is_string($item['code'] ?? null)
                || ! preg_match('/\A\d{1,2}(?:\.\d{1,4}){1,5}\z/D', $item['code'])
                || ! is_string($item['label'] ?? null) || trim($item['label']) === ''
                || ! is_string($item['version'] ?? null) || trim($item['version']) === ''
                || ! is_string($item['level'] ?? null) || trim($item['level']) === ''
                || ! is_string($item['locator'] ?? null) || trim($item['locator']) === ''
                || $item['year'] < 2000 || $item['year'] > 2100
                || ! $this->safeSource($item['source_url'] ?? null)) {
                throw new RuntimeException('NOMENCLATURE_ENTRY_INVALID');
            }
            $seen[$key] = true;
        }
        $observations = $data['planning_observations'] ?? [];
        if (!is_array($observations) || !array_is_list($observations)) {
            throw new RuntimeException('PLANNING_OBSERVATION_SCHEMA_INVALID');
        }
        $observationIds = [];
        foreach ($observations as $row) {
            if (!is_array($row)) throw new RuntimeException('PLANNING_OBSERVATION_INVALID');
            foreach (['id','organization_label','document_label','document_version','locator','hierarchy_locator','code','parent_code','label','indicator_label_summary','unit','scope_note'] as $field) {
                if (!is_string($row[$field] ?? null) || trim($row[$field]) === '') {
                    throw new RuntimeException('PLANNING_OBSERVATION_FIELD_INVALID');
                }
            }
            if (isset($observationIds[$row['id']])
                || ($row['jurisdiction_id'] ?? null) !== 'ID-DIY-YOG'
                || ($row['artifact_type'] ?? null) !== 'RENSTRA'
                || ($row['artifact_stage'] ?? null) !== 'UNVERIFIED_PUBLIC_COPY'
                || ($row['indicator_role'] ?? null) !== 'PLANNED_OUTPUT'
                || ($row['level'] ?? null) !== 'SUB_KEGIATAN'
                || ($row['evidence_state'] ?? null) !== 'OFFICIAL_PUBLIC_PDF_VISUAL_OBSERVATION_UNPINNED'
                || ($row['rights'] ?? null) !== 'NOT_ASSESSED'
                || !array_key_exists('source_sha256',$row) || $row['source_sha256'] !== null
                || !preg_match('/\A\d{1,2}(?:\.\d{1,4}){1,5}\z/D',$row['code'])
                || !str_starts_with($row['code'],$row['parent_code'].'.')
                || !is_string($row['observed_on'] ?? null) || !$this->validDate($row['observed_on'])
                || !$this->safeSource($row['source_url'] ?? null)
                || !is_array($row['periods'] ?? null) || !array_is_list($row['periods']) || count($row['periods']) < 2) {
                throw new RuntimeException('PLANNING_OBSERVATION_SCOPE_INVALID');
            }
            $observationIds[$row['id']] = true;
            $years = [];
            foreach ($row['periods'] as $period) {
                if (!is_array($period) || !is_int($period['year'] ?? null) || $period['year'] < 2000 || $period['year'] > 2100
                    || isset($years[$period['year']]) || !is_string($period['target_literal'] ?? null)
                    || !preg_match('/\A\d+(?:[.,]\d+)?\z/D',$period['target_literal'])) {
                    throw new RuntimeException('PLANNING_OBSERVATION_PERIOD_INVALID');
                }
                $years[$period['year']] = true;
            }
        }
        foreach ($data['sectoral_triggers'] as $trigger) {
            if (! isset($ids[$trigger['affair_id'] ?? ''])) {
                throw new RuntimeException('SECTORAL_TRIGGER_INVALID');
            }
            foreach ($trigger['source_candidates'] as $candidate) {
                if (! $this->safeSource($candidate['url'] ?? null)) {
                    throw new RuntimeException('SECTORAL_SOURCE_INVALID');
                }
            }
        }
        if (($data['gates']['legal_harmonization'] ?? null) !== 'NOT_ASSESSED'
            || ($data['gates']['production_admission'] ?? null) !== 'DENIED') {
            throw new RuntimeException('AFFAIRS_GATES_INVALID');
        }
        return $data;
    }

    private function safeSource(mixed $url): bool
    {
        if (! is_string($url) || ! filter_var($url, FILTER_VALIDATE_URL)) return false;
        $parts = parse_url($url);
        return is_array($parts) && ($parts['scheme'] ?? null) === 'https'
            && ! isset($parts['user']) && ! isset($parts['pass']) && ! isset($parts['port'])
            && in_array(strtolower((string) ($parts['host'] ?? '')), [
                'jdih.kemenkeu.go.id', 'jdih.jogjakota.go.id',
                'peraturan.bpk.go.id', 'peraturan.go.id', 'www.peraturan.go.id',
                'bkad.kepriprov.go.id', 'lingkunganhidup.jogjakota.go.id',
            ], true);
    }
}
