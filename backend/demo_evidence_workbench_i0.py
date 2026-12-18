"""Generate a static SYNTHETIC local demo; no DB connection or application routes."""
from __future__ import annotations
import argparse
from datetime import datetime, timezone
from pathlib import Path
from uuid import UUID
from app.evidence_workbench_i0 import render_inspection_html


def main() -> None:
    parser = argparse.ArgumentParser()
    parser.add_argument('--output', required=True, type=Path)
    args = parser.parse_args()
    report = {
        'state': 'SYNTHETIC_INSPECTION_ONLY',
        'document_version_id': str(UUID(int=123)),
        'as_of': datetime.now(timezone.utc).isoformat(),
        'units': [
            {'sequence_index': 0, 'unit_type': 'PAGE', 'page_start': 1,
             'preview': 'SIMULASI RPJMD: Arah kebijakan pembangunan wilayah — dokumen sintetis untuk demo.',
             'content_sha256': 'a' * 64, 'reason_codes': ('NO_VERIFIED_ADMISSION',)},
            {'sequence_index': 1, 'unit_type': 'PARAGRAPH', 'page_start': 1,
             'preview': 'SIMULASI RKPD: Program peningkatan layanan. Koherensi belum dinilai; provenance memerlukan review.',
             'content_sha256': 'b' * 64, 'reason_codes': ('ASSESSMENT_NOT_PERSISTED',)},
            {'sequence_index': 2, 'unit_type': 'TABLE_CELL', 'page_start': 2,
             'preview': 'SIMULASI RENJA: Indikator output (belum ada bukti outcome atau dampak).',
             'content_sha256': 'c' * 64, 'reason_codes': ('NO_ADJUDICATION',)},
        ],
    }
    args.output.parent.mkdir(parents=True, exist_ok=True)
    args.output.write_text(render_inspection_html(report), encoding='utf-8')
    print('SYNTHETIC_DEMO_CREATED=' + str(args.output.resolve()))
    print('PRODUCTION_CONSUMPTION=DENIED')
    print('DB_CONTACTED=NO')


if __name__ == '__main__':
    main()
