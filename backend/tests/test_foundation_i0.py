"""Run: cd backend && python -m unittest discover -s tests -p test_foundation_i0.py -v"""
import unittest
from app.foundation_i0 import evaluate_source, validate_reference


BASE = dict(
    source_identity='source-1', source_authority='OFFICIAL', retrieval_method='official API',
    retrieval_time='2026-10-09T13:00:00+07:00', rights_jurisdiction='ID',
    usage_right_state='PRODUCTION_PERMITTED', retention_constraint='DEFINED',
    redistribution_constraint='DEFINED', privacy_constraint='DEFINED',
    copyright_or_database_right_constraint='DEFINED', admission_zone='Z2_PRODUCTION_ADMITTED',
    admission_basis='human-reviewed rights evidence', review_state='QUALIFIED',
    provenance={'record': 'source-1', 'digest': 'a' * 64},
    point_in_time_state={'knowledge_time': '2026-10-09T13:00:00+07:00', 'applicable_time': '2026-10-01'},
    reproducibility_state='REPRODUCIBLE',
)

class TestFoundationI0(unittest.TestCase):
    def test_prohibited_rejected(self):
        self.assertEqual(evaluate_source({'admission_zone': 'Z0_PROHIBITED'}).state, 'REJECTED')

    def test_missing_rights_held(self):
        s = {**BASE, 'usage_right_state': None}
        self.assertEqual(evaluate_source(s).state, 'HOLD')

    def test_research_cannot_qualify_production(self):
        s = {**BASE, 'admission_zone': 'Z1_RESEARCH_ONLY'}
        self.assertFalse(evaluate_source(s).production_eligible)

    def test_uncertain_rights_review(self):
        s = {**BASE, 'usage_right_state': 'UNKNOWN'}
        self.assertEqual(evaluate_source(s).state, 'REVIEW_REQUIRED')

    def test_valid_rights_are_not_final_finding(self):
        result = evaluate_source(BASE)
        self.assertEqual(result.state, 'PRODUCTION_PRECONDITIONS_MET')
        self.assertIn('CAPABILITY_SPECIFIC_GATES_STILL_REQUIRED', result.reasons)

    def test_derived_never_inherits_authority(self):
        s = {**BASE, 'admission_zone': 'Z3_DERIVED_OUTPUT'}
        self.assertFalse(evaluate_source(s).production_eligible)

    def test_missing_reference_provenance_hold(self):
        self.assertEqual(validate_reference({'object_id': 'x'}).state, 'HOLD')

    def test_unknown_reference_authority_hold(self):
        ref = dict(object_id='x', object_type='document', source_reference='s',
                   authority_state='UNKNOWN', provenance_reference='p',
                   applicable_time='2026-01-01', knowledge_time='2026-10-09T10:00:00+07:00',
                   version='v1', review_state='QUALIFIED')
        self.assertEqual(validate_reference(ref).state, 'REVIEW_REQUIRED')

if __name__ == '__main__':
    unittest.main()
