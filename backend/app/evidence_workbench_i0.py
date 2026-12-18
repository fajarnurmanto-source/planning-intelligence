"""I0 evidence inspection vertical slice: read-only source provenance + denial-first view.

This module exposes no API. Displayed text remains an inspection candidate and is
never usable as a qualified production finding. Use access-control review before
binding this service to any HTTP route.
"""
from __future__ import annotations

from dataclasses import asdict, dataclass
from datetime import datetime, timezone
from html import escape
from typing import Any
from uuid import UUID

from sqlalchemy import select
from sqlalchemy.orm import Session

from .admission_persistence_i0 import inspect_persisted_admission
from .models import DocumentVersion, ParsingRun, SourceUnit

MAX_UNITS = 80
MAX_PREVIEW_CHARS = 260


@dataclass(frozen=True)
class InspectionUnit:
    id: str
    unit_type: str
    sequence_index: int
    page_start: int | None
    preview: str
    content_sha256: str
    decision_state: str
    production_allowed: bool
    reason_codes: tuple[str, ...]


def _uuid(value: Any) -> UUID | None:
    try:
        return UUID(str(value))
    except (TypeError, ValueError, AttributeError):
        return None


def inspect_document_version(session: Session, *, document_version_id: Any,
                             as_of: datetime, limit: int = 40) -> dict[str, Any]:
    """Inspect the most recent successful parser run; do not authorize consumption.

    Call only from a trusted local context. No user-facing route is registered.
    Database errors fail closed. Raw text is purposefully preview-length only.
    """
    version_id = _uuid(document_version_id)
    if version_id is None or not isinstance(as_of, datetime) or as_of.tzinfo is None or as_of.utcoffset() is None:
        return {'state': 'HOLD', 'reason': 'INVALID_REQUEST', 'units': [], 'production_allowed': False}
    if type(limit) is not int or limit < 1 or limit > MAX_UNITS:
        return {'state': 'HOLD', 'reason': 'INVALID_LIMIT', 'units': [], 'production_allowed': False}
    try:
        version = session.get(DocumentVersion, version_id)
        if version is None:
            return {'state': 'HOLD', 'reason': 'VERSION_NOT_FOUND', 'units': [], 'production_allowed': False}
        run = session.execute(
            select(ParsingRun).where(
                ParsingRun.document_version_id == version_id,
                ParsingRun.status == 'SUCCEEDED',
                ParsingRun.created_at <= as_of,
            ).order_by(ParsingRun.created_at.desc(), ParsingRun.id.desc()).limit(1)
        ).scalar_one_or_none()
        if run is None:
            return {'state': 'HOLD', 'reason': 'NO_SUCCEEDED_PARSE_AS_OF', 'units': [], 'production_allowed': False,
                    'document_version_id': str(version_id)}
        rows = session.execute(
            select(SourceUnit).where(
                SourceUnit.document_version_id == version_id,
                SourceUnit.parsing_run_id == run.id,
            ).order_by(SourceUnit.sequence_index, SourceUnit.id).limit(limit)
        ).scalars().all()
        items = []
        for unit in rows:
            decision = inspect_persisted_admission(
                session, document_version_id=version_id, source_unit_id=unit.id, use_time=as_of
            )
            # Both the persistence adapter and this workbench are non-authorizing by design.
            items.append(InspectionUnit(
                id=str(unit.id), unit_type=str(unit.unit_type),
                sequence_index=unit.sequence_index, page_start=unit.page_start,
                preview=(unit.normalized_text or unit.raw_text or '')[:MAX_PREVIEW_CHARS],
                content_sha256=str(unit.content_sha256),
                decision_state=decision.state, production_allowed=False,
                reason_codes=decision.reasons,
            ))
        return {'state': 'INSPECTION_ONLY', 'reason': 'NOT_PRODUCTION_EVIDENCE',
                'document_version_id': str(version_id), 'parsing_run_id': str(run.id),
                'as_of': as_of.isoformat(), 'production_allowed': False,
                'units': [asdict(item) for item in items]}
    except Exception:
        return {'state': 'HOLD', 'reason': 'INSPECTION_READ_FAILED', 'units': [], 'production_allowed': False}


def render_inspection_html(report: dict[str, Any]) -> str:
    """Escaped, static, offline inspection page. No scripts or external assets."""
    rows = []
    for item in report.get('units', []):
        reason = ', '.join(map(str, item.get('reason_codes', []))) or 'NOT_QUALIFIED'
        rows.append('<tr><td>{}</td><td>{}</td><td>{}</td><td><div class="preview">{}</div></td><td>{}</td><td>DENY · {}</td></tr>'.format(
            escape(str(item.get('sequence_index', ''))), escape(str(item.get('unit_type', ''))),
            escape(str(item.get('page_start') or '—')), escape(str(item.get('preview', ''))),
            escape(str(item.get('content_sha256', ''))[:16]) + '…', escape(reason)))
    content = '\n'.join(rows) if rows else '<tr><td colspan="6">Tidak ada unit sumber untuk ditampilkan.</td></tr>'
    return '''<!doctype html><html lang="id"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>PI · Evidence Inspection Workbench</title><style>
body{{background:#f7f8fc;color:#1a2634;font:15px system-ui,sans-serif;max-width:1180px;margin:34px auto;padding:0 20px}}h1{{font-size:26px;margin:7px 0}}.lead{{color:#566273}}.tag{{display:inline-block;background:#e5ebf6;color:#294575;padding:6px 10px;border-radius:7px;font-weight:650}}.warn{{padding:15px 18px;border-left:4px solid #ab7520;background:#fff6e4;margin:22px 0}}table{{border-collapse:collapse;background:white;width:100%;box-shadow:0 3px 18px #0a1e4210}}th,td{{padding:13px;text-align:left;vertical-align:top;border-bottom:1px solid #e8edf3}}th{{background:#edf2f9}}.preview{{max-width:380px;white-space:pre-wrap;overflow-wrap:anywhere}}td:nth-child(6){{color:#a43b30;font-weight:650;font-size:13px}}small{{color:#667486}}code{{overflow-wrap:anywhere}}</style></head><body>
<span class="tag">I0 · LOCAL INSPECTION · NON-AUTHORIZING</span><h1>Evidence Inspection Workbench</h1><p class="lead">Planning Intelligence · Preview source-unit dengan provenance dan admission guard.</p><div class="warn"><strong>Semua evidence belum diotorisasi untuk kesimpulan produksi.</strong> Parsing sukses ≠ evidence admitted. Tampilan ini hanya untuk inspeksi; bukan hasil audit kebijakan.</div>
<p><strong>Status:</strong> {state} · <strong>Versi dokumen:</strong> <code>{version}</code><br><small>As-of: {as_of}</small></p><table><thead><tr><th>#</th><th>Unit</th><th>Hal.</th><th>Cuplikan sumber</th><th>SHA256</th><th>Production gate</th></tr></thead><tbody>{rows}</tbody></table><p><small>Offline static view; tidak mengakses API, tidak menerbitkan approval, tidak mengubah database.</small></p></body></html>'''.format(
        state=escape(str(report.get('state', 'HOLD'))),
        version=escape(str(report.get('document_version_id', 'UNKNOWN'))),
        as_of=escape(str(report.get('as_of', 'UNKNOWN'))), rows=content)
