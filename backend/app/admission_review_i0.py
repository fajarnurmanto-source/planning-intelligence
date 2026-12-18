"""I0 advisory admission review; never grants production authorization.

This module is a pure, fail-closed diagnostic for SDEA-01/SCF-00.
Authoritative admission requires independently verified rights evidence,
authorized human review, persistence, and a consumption-time enforcement gate.
"""
from __future__ import annotations

from datetime import date, datetime
from typing import Any, Mapping

from .foundation_i0 import GateResult, evaluate_source, validate_reference

_UNCERTAIN = frozenset({'', 'UNKNOWN', 'UNVERIFIED', 'CANDIDATE', 'DEFINED', 'UNSPECIFIED', 'NONE', 'PENDING'})


def _date_or_datetime(value: Any) -> bool:
    if isinstance(value, datetime):
        return value.tzinfo is not None and value.utcoffset() is not None
    if isinstance(value, date):
        return True
    if not isinstance(value, str) or not value.strip():
        return False
    try:
        if 'T' in value or 't' in value or ' ' in value:
            v = datetime.fromisoformat(value.replace('Z', '+00:00'))
            return v.tzinfo is not None and v.utcoffset() is not None
        date.fromisoformat(value)
        return True
    except ValueError:
        return False


def review_admission_candidate(source: Mapping[str, Any], reference: Mapping[str, Any]) -> GateResult:
    """Structural/risk screening only; no positive production authorization.

    Identity, self-declared reviewer, and self-declared rights never constitute
    independently verified production rights or decision authority.
    """
    if not isinstance(source, Mapping) or not isinstance(reference, Mapping):
        return GateResult('HOLD', False, False, ('INVALID_INPUT_SHAPE',))

    source_result = evaluate_source(source)
    if source_result.state == 'REJECTED':
        return source_result
    if source.get('admission_zone') == 'Z3_DERIVED_OUTPUT':
        return GateResult('HOLD', False, False, ('DERIVED_LINEAGE_NOT_VERIFIED',))
    if source.get('admission_zone') == 'Z1_RESEARCH_ONLY':
        return GateResult('RESEARCH_ONLY', False, source_result.research_eligible,
                          ('NO_PRODUCTION_FINDING',))
    if source_result.state != 'PRODUCTION_PRECONDITIONS_MET':
        return GateResult(source_result.state, False, source_result.research_eligible, source_result.reasons)

    reference_result = validate_reference(reference)
    if reference_result.state != 'REFERENCE_VALID_ONLY':
        return GateResult(reference_result.state, False, False, reference_result.reasons)

    temporal = source.get('point_in_time_state')
    if not isinstance(temporal, Mapping) or not _date_or_datetime(temporal.get('applicable_time')):
        return GateResult('HOLD', False, False, ('INVALID_SOURCE_APPLICABLE_TIME',))
    if not _date_or_datetime(reference.get('applicable_time')):
        return GateResult('HOLD', False, False, ('INVALID_REFERENCE_APPLICABLE_TIME',))
    if str(reference.get('source_reference')) != str(source.get('source_identity')):
        return GateResult('HOLD', False, False, ('SOURCE_REFERENCE_MISMATCH',))

    for field in ('retention_constraint', 'redistribution_constraint',
                  'privacy_constraint', 'copyright_or_database_right_constraint'):
        value = source.get(field)
        if not isinstance(value, str) or value.strip().upper() in _UNCERTAIN:
            return GateResult('REVIEW_REQUIRED', False, False,
                              ('UNVERIFIED_CONSTRAINT:' + field,))

    if source.get('individual_profiling') is True:
        return GateResult('REVIEW_REQUIRED', False, False,
                          ('INDIVIDUAL_PROFILING_REQUIRES_SEPARATE_AUTHORIZATION',))

    # Even coherent metadata is self-declared until a separate trusted authority
    # record and human-review process are established and verified at use time.
    return GateResult('REVIEW_REQUIRED', False, False,
                      ('INDEPENDENT_RIGHTS_EVIDENCE_NOT_VERIFIED',
                       'AUTHORIZED_HUMAN_REVIEW_NOT_VERIFIED',
                       'PERSISTENT_ADMISSION_DECISION_NOT_VERIFIED'))
