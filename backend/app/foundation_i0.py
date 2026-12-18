"""I0 SDEA-01/SCF-00 pure, fail-closed admission and reference validation.

Provisional implementation slice: no database writes, no production integration.
"""
from __future__ import annotations

from dataclasses import dataclass
from datetime import datetime
from typing import Any, Mapping

ZONES = frozenset({'Z0_PROHIBITED', 'Z1_RESEARCH_ONLY', 'Z2_PRODUCTION_ADMITTED', 'Z3_DERIVED_OUTPUT'})
SOURCE_FIELDS = frozenset({
    'source_identity', 'source_authority', 'retrieval_method', 'retrieval_time',
    'rights_jurisdiction', 'usage_right_state', 'retention_constraint',
    'redistribution_constraint', 'privacy_constraint',
    'copyright_or_database_right_constraint', 'admission_zone', 'admission_basis',
    'review_state', 'provenance', 'point_in_time_state', 'reproducibility_state',
})
REFERENCE_FIELDS = frozenset({
    'object_id', 'object_type', 'source_reference', 'authority_state',
    'provenance_reference', 'applicable_time', 'knowledge_time', 'version', 'review_state',
})


@dataclass(frozen=True)
class GateResult:
    state: str
    production_eligible: bool
    research_eligible: bool
    reasons: tuple[str, ...]


def _present(value: Any) -> bool:
    return value is not None and value != '' and value != {} and value != []


def _known_time(value: Any) -> bool:
    if not _present(value):
        return False
    if isinstance(value, datetime):
        return value.tzinfo is not None and value.utcoffset() is not None
    if not isinstance(value, str):
        return False
    try:
        parsed = datetime.fromisoformat(value.replace('Z', '+00:00'))
        return parsed.tzinfo is not None and parsed.utcoffset() is not None
    except ValueError:
        return False


def validate_reference(ref: Mapping[str, Any]) -> GateResult:
    """Check structural fitness, not legal authority or domain qualification."""
    missing = sorted(k for k in REFERENCE_FIELDS if not _present(ref.get(k)))
    if missing:
        return GateResult('HOLD', False, False, ('MISSING_REFERENCE_FIELDS:' + ','.join(missing),))
    if not _known_time(ref['knowledge_time']):
        return GateResult('HOLD', False, False, ('KNOWLEDGE_TIME_UNKNOWN',))
    if ref['review_state'] not in ('QUALIFIED', 'HOLD', 'REVIEW_REQUIRED', 'REJECTED', 'UNKNOWN'):
        return GateResult('REVIEW_REQUIRED', False, False, ('UNRECOGNIZED_REVIEW_STATE',))
    if ref['authority_state'] in ('UNKNOWN', 'UNVERIFIED', 'CANDIDATE'):
        return GateResult('REVIEW_REQUIRED', False, False, ('AUTHORITY_NOT_ESTABLISHED',))
    # Valid reference format never establishes suitability for production use.
    return GateResult('REFERENCE_VALID_ONLY', False, True, ('IDENTITY_IS_NOT_AUTHORITY',))


def evaluate_source(source: Mapping[str, Any]) -> GateResult:
    """Conservative admissibility precondition; never issues qualified findings."""
    zone = source.get('admission_zone')
    if zone == 'Z0_PROHIBITED':
        return GateResult('REJECTED', False, False, ('PROHIBITED_SOURCE',))
    if zone not in ZONES:
        return GateResult('REVIEW_REQUIRED', False, False, ('UNKNOWN_ADMISSION_ZONE',))
    missing = sorted(k for k in SOURCE_FIELDS if not _present(source.get(k)))
    if missing:
        return GateResult('HOLD', False, False, ('MISSING_SOURCE_FIELDS:' + ','.join(missing),))
    if not _known_time(source['retrieval_time']):
        return GateResult('HOLD', False, False, ('RETRIEVAL_TIME_UNKNOWN',))
    if not isinstance(source['point_in_time_state'], Mapping) or not (
        _known_time(source['point_in_time_state'].get('knowledge_time')) and
        _present(source['point_in_time_state'].get('applicable_time'))
    ):
        return GateResult('HOLD', False, False, ('POINT_IN_TIME_INCOMPLETE',))
    if zone == 'Z1_RESEARCH_ONLY':
        return GateResult('RESEARCH_ONLY', False, True, ('NO_PRODUCTION_FINDING',))
    if source['review_state'] != 'QUALIFIED':
        return GateResult('REVIEW_REQUIRED', False, zone == 'Z1_RESEARCH_ONLY', ('ADMISSION_REVIEW_NOT_QUALIFIED',))
    if source['source_authority'] in ('UNKNOWN', 'UNVERIFIED', 'CANDIDATE'):
        return GateResult('REVIEW_REQUIRED', False, False, ('SOURCE_AUTHORITY_UNCERTAIN',))
    if source['usage_right_state'] != 'PRODUCTION_PERMITTED':
        return GateResult('REVIEW_REQUIRED', False, False, ('NO_CLEAR_PRODUCTION_USAGE_RIGHT',))
    if zone == 'Z3_DERIVED_OUTPUT':
        return GateResult('HOLD', False, True, ('DERIVED_REQUIRES_SOURCE_AND_TRANSFORMATION_VALIDATION',))
    # Provisional: eligibility only, not a factual, regulatory, or decision finding.
    return GateResult('PRODUCTION_PRECONDITIONS_MET', True, True, ('CAPABILITY_SPECIFIC_GATES_STILL_REQUIRED',))
