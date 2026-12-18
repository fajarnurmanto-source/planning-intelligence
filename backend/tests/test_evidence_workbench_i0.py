import unittest
from datetime import datetime, timezone
from unittest.mock import MagicMock, patch
from uuid import uuid4

from app.evidence_workbench_i0 import inspect_document_version, render_inspection_html


class TestEvidenceWorkbenchI0(unittest.TestCase):
    def setUp(self):
        self.vid = uuid4()
        self.when = datetime(2026, 10, 10, tzinfo=timezone.utc)
        self.db = MagicMock()

    def test_rejects_invalid_id(self):
        self.assertEqual(inspect_document_version(self.db, document_version_id='oops', as_of=self.when)['state'], 'HOLD')
        self.db.assert_not_called()

    def test_rejects_naive_time(self):
        self.assertEqual(inspect_document_version(self.db, document_version_id=self.vid, as_of=datetime(2026, 10, 10))['reason'], 'INVALID_REQUEST')

    def test_rejects_bad_limit(self):
        for limit in (-1, 0, 81, True, '2'):
            self.assertEqual(inspect_document_version(self.db, document_version_id=self.vid, as_of=self.when, limit=limit)['reason'], 'INVALID_LIMIT')

    def test_version_not_found(self):
        self.db.get.return_value = None
        self.assertEqual(inspect_document_version(self.db, document_version_id=self.vid, as_of=self.when)['reason'], 'VERSION_NOT_FOUND')

    def test_no_succeeded_run(self):
        self.db.get.return_value = object()
        self.db.execute.return_value.scalar_one_or_none.return_value = None
        self.assertEqual(inspect_document_version(self.db, document_version_id=self.vid, as_of=self.when)['reason'], 'NO_SUCCEEDED_PARSE_AS_OF')

    def test_real_source_units_are_displayed_denied(self):
        self.db.get.return_value = object()
        run = MagicMock(id=uuid4())
        self.db.execute.side_effect = [MagicMock(scalar_one_or_none=lambda: run), MagicMock(scalars=lambda: MagicMock(all=lambda: [MagicMock(id=uuid4(), unit_type='PARAGRAPH', sequence_index=1, page_start=2, normalized_text='Sample evidence', raw_text='Other', content_sha256='a'*64)]))]
        with patch('app.evidence_workbench_i0.inspect_persisted_admission') as gate:
            gate.return_value = MagicMock(state='HOLD', reasons=('NO_ADJUDICATION',))
            report = inspect_document_version(self.db, document_version_id=self.vid, as_of=self.when)
        self.assertEqual(report['state'], 'INSPECTION_ONLY')
        self.assertFalse(report['production_allowed'])
        self.assertEqual(report['units'][0]['preview'], 'Sample evidence')
        self.assertFalse(report['units'][0]['production_allowed'])
        self.assertEqual(report['units'][0]['reason_codes'], ('NO_ADJUDICATION',))

    def test_no_permission_even_with_fake_gate_allow(self):
        self.db.get.return_value = object()
        run = MagicMock(id=uuid4())
        unit = MagicMock(id=uuid4(), unit_type='PAGE', sequence_index=0, page_start=1, normalized_text='x', raw_text='x', content_sha256='b'*64)
        self.db.execute.side_effect = [MagicMock(scalar_one_or_none=lambda: run), MagicMock(scalars=lambda: MagicMock(all=lambda: [unit]))]
        with patch('app.evidence_workbench_i0.inspect_persisted_admission') as gate:
            gate.return_value = MagicMock(state='APPROVED', allowed=True, reasons=())
            report = inspect_document_version(self.db, document_version_id=self.vid, as_of=self.when)
        self.assertFalse(report['units'][0]['production_allowed'])

    def test_adapter_exception_closed(self):
        self.db.get.side_effect = RuntimeError('db fail')
        self.assertEqual(inspect_document_version(self.db, document_version_id=self.vid, as_of=self.when)['reason'], 'INSPECTION_READ_FAILED')

    def test_html_escapes_content(self):
        html = render_inspection_html({'state': '<script>', 'units': [{'sequence_index': 0, 'unit_type': 'TEXT', 'preview': '<script>alert(1)</script>', 'reason_codes': ('HOLD',)}]})
        self.assertNotIn('<script>', html)
        self.assertIn('&lt;script&gt;', html)
        self.assertIn('DENY', html)

    def test_empty_html_is_standalone(self):
        html = render_inspection_html({'state': 'HOLD', 'units': []})
        self.assertIn('<!doctype html>', html)
        self.assertIn('Tidak ada unit', html)


if __name__ == '__main__':
    unittest.main()
