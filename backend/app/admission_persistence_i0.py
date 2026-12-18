"""I0 SDEA-01/SCF-00: read-only binding and fail-closed production-use guard.

Candidate only; no API registration, mutation, approval issuing or migration application.
Never infer production authority from reviewer/rights JSON fields. The R3.1 database
currently prohibits APPROVED, and this interface deliberately denies all production use.
"""
from __future__ import annotations

from dataclasses import dataclass
from datetime import datetime, timezone
from typing import Any, Mapping
from uuid import UUID

from sqlalchemy import text
from sqlalchemy.orm import Session


@dataclass(frozen=True)
class ConsumptionDecision:
    allowed: bool
    state: str
    reasons: tuple[str, ...]
    assessment_id: str | None = None
    adjudication_id: str | None = None


def _utc_time(value: Any) -> datetime | None:
    if isinstance(value, str):
        try:
            value = datetime.fromisoformat(value.replace('Z', '+00:00'))
        except ValueError:
            return None
    if not isinstance(value, datetime) or value.tzinfo is None or value.utcoffset() is None:
        return None
    return value.astimezone(timezone.utc)


def _identifier(value: Any) -> str | None:
    try:
        return str(UUID(str(value)))
    except (ValueError, TypeError, AttributeError):
        return None


def resolve_candidate_snapshot(
    *, document_version_id: Any, source_unit_id: Any, use_time: Any,
    assessments: list[Mapping[str, Any]], adjudications: list[Mapping[str, Any]],
) -> ConsumptionDecision:
    """Evaluate identity/temporal consistency, never issue production permission.

    Caller-provided rows are NOT trusted proof; even a forged APPROVED record cannot
    authorize production. Database binding merely narrows the candidate snapshot.
    """
    version = _identifier(document_version_id)
    unit = _identifier(source_unit_id) if source_unit_id is not None else None
    at = _utc_time(use_time)
    if version is None or (source_unit_id is not None and unit is None) or at is None:
        return ConsumptionDecision(False, 'HOLD', ('INVALID_IDENTITY_OR_TIME',))
    if not isinstance(assessments, list) or not isinstance(adjudications, list):
        return ConsumptionDecision(False, 'HOLD', ('INVALID_LEDGER_SHAPE',))
    if not assessments:
        return ConsumptionDecision(False, 'HOLD', ('NO_ASSESSMENT',))
    applicable: list[Mapping[str, Any]] = []
    for a in assessments:
        if not isinstance(a, Mapping):
            return ConsumptionDecision(False, 'HOLD', ('MALFORMED_ASSESSMENT',))
        if _identifier(a.get('document_version_id')) != version or (
            _identifier(a.get('source_unit_id')) if a.get('source_unit_id') is not None else None
        ) != unit:
            return ConsumptionDecision(False, 'HOLD', ('CROSS_SOURCE_ASSESSMENT',))
        knowledge = _utc_time(a.get('knowledge_time'))
        recorded = _utc_time(a.get('recorded_at'))
        if knowledge is None or recorded is None:
            return ConsumptionDecision(False, 'HOLD', ('ASSESSMENT_TIME_UNKNOWN',))
        if knowledge > at or recorded > at:
            continue
        start = _utc_time(a.get('applicable_from')) if a.get('applicable_from') is not None else None
        end = _utc_time(a.get('applicable_until')) if a.get('applicable_until') is not None else None
        if (a.get('applicable_from') is not None and start is None) or (a.get('applicable_until') is not None and end is None):
            return ConsumptionDecision(False, 'HOLD', ('ASSESSMENT_INTERVAL_INVALID',))
        if start is not None and at < start or end is not None and at >= end:
            continue
        applicable.append(a)
    if not applicable:
        return ConsumptionDecision(False, 'HOLD', ('NO_APPLICABLE_ASSESSMENT',))
    if len(applicable) != 1:
        return ConsumptionDecision(False, 'HOLD', ('AMBIGUOUS_ASSESSMENT',))
    a = applicable[0]
    aid = _identifier(a.get('id'))
    if aid is None:
        return ConsumptionDecision(False, 'HOLD', ('ASSESSMENT_ID_INVALID',))
    if a.get('admission_zone') == 'Z0_PROHIBITED':
        return ConsumptionDecision(False, 'REJECTED', ('PROHIBITED_SOURCE',), aid)
    if a.get('admission_zone') != 'Z2_PRODUCTION_ADMITTED' or a.get('assessment_state') != 'CANDIDATE_READY':
        return ConsumptionDecision(False, 'HOLD', ('ADMISSION_PRECONDITIONS_NOT_MET',), aid)
    events = []
    for event in adjudications:
        if not isinstance(event, Mapping):
            return ConsumptionDecision(False, 'HOLD', ('MALFORMED_ADJUDICATION',), aid)
        if _identifier(event.get('assessment_id')) != aid:
            return ConsumptionDecision(False, 'HOLD', ('CROSS_ASSESSMENT_ADJUDICATION',), aid)
        k = _utc_time(event.get('knowledge_time'))
        r = _utc_time(event.get('recorded_at'))
        if k is None or r is None:
            return ConsumptionDecision(False, 'HOLD', ('ADJUDICATION_TIME_UNKNOWN',), aid)
        if k <= at and r <= at:
            events.append(event)
    if not events:
        return ConsumptionDecision(False, 'HOLD', ('NO_ADJUDICATION',), aid)
    ids = [_identifier(e.get('id')) for e in events]
    if any(x is None for x in ids) or len(set(ids)) != len(ids):
        return ConsumptionDecision(False, 'HOLD', ('INVALID_ADJUDICATION_ID',), aid)
    superseded = {_identifier(e.get('supersedes_adjudication_id')) for e in events if e.get('supersedes_adjudication_id') is not None}
    heads = [e for e in events if _identifier(e.get('id')) not in superseded]
    if len(heads) != 1:
        return ConsumptionDecision(False, 'HOLD', ('AMBIGUOUS_ADJUDICATION_HEAD',), aid)
    head = heads[0]
    hid = _identifier(head.get('id'))
    if head.get('decision') == 'REVOKED':
        return ConsumptionDecision(False, 'REVOKED', ('ADMISSION_REVOKED',), aid, hid)
    if head.get('decision') == 'REJECTED':
        return ConsumptionDecision(False, 'REJECTED', ('ADMISSION_REJECTED',), aid, hid)
    if head.get('decision') == 'APPROVED':
        return ConsumptionDecision(False, 'HOLD', ('UNVERIFIED_APPROVAL_NOT_AUTHORITY',), aid, hid)
    return ConsumptionDecision(False, 'HOLD', ('NO_VERIFIED_APPROVAL',), aid, hid)


_ASSESSMENT_SELECT = text('''
SELECT id, document_version_id, source_unit_id, assessment_state, admission_zone,
       knowledge_time, recorded_at, applicable_from, applicable_until
FROM i0_admission_assessments
WHERE document_version_id = :version_id AND source_unit_id IS NOT DISTINCT FROM :unit_id
ORDER BY recorded_at, id
''')
_ADJUDICATION_SELECT = text('''
SELECT id, assessment_id, supersedes_adjudication_id, decision,
       knowledge_time, recorded_at, effective_from, effective_until
FROM i0_admission_adjudications
WHERE assessment_id = :assessment_id
ORDER BY recorded_at, id
''')


def inspect_persisted_admission(
    session: Session, *, document_version_id: Any, source_unit_id: Any, use_time: Any
) -> ConsumptionDecision:
    """Read-only adapter. Unexpected data/DB errors deny, never authorize.

    Invoking this is NOT integration with the application evidence-consumption path.
    """
    version = _identifier(document_version_id)
    unit = _identifier(source_unit_id) if source_unit_id is not None else None
    if version is None or (source_unit_id is not None and unit is None) or _utc_time(use_time) is None:
        return ConsumptionDecision(False, 'HOLD', ('INVALID_IDENTITY_OR_TIME',))
    try:
        assessments = [dict(row) for row in session.execute(
            _ASSESSMENT_SELECT, {'version_id': UUID(version), 'unit_id': UUID(unit) if unit else None}
        ).mappings().all()]
        if len(assessments) != 1:
            return resolve_candidate_snapshot(
                document_version_id=version, source_unit_id=unit,
                use_time=use_time, assessments=assessments, adjudications=[]
            )
        adjudications = [dict(row) for row in session.execute(
            _ADJUDICATION_SELECT, {'assessment_id': assessments[0]['id']}
        ).mappings().all()]
        return resolve_candidate_snapshot(
            document_version_id=version, source_unit_id=unit,
            use_time=use_time, assessments=assessments, adjudications=adjudications
        )
    except Exception:
        return ConsumptionDecision(False, 'HOLD', ('LEDGER_READ_FAILED',))
