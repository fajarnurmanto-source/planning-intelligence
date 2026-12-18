"""Adversarial I0 admission screening tests (no database or production grant)."""
import unittest
from app.admission_review_i0 import review_admission_candidate

SOURCE = dict(
    source_identity='s1', source_authority='OFFICIAL', retrieval_method='official API',
    retrieval_time='2026-10-09T13:00:00+07:00', rights_jurisdiction='ID',
    usage_right_state='PRODUCTION_PERMITTED', retention_constraint='PERMITTED_FOR_REVIEWED_SCOPE',
    redistribution_constraint='NOT_PERMITTED', privacy_constraint='AGGREGATE_ONLY',
    copyright_or_database_right_constraint='RESTRICTED', admission_zone='Z2_PRODUCTION_ADMITTED',
    admission_basis='self-declared', review_state='QUALIFIED',
    provenance={'id': 'x'}, point_in_time_state={
        'knowledge_time':'2026-10-09T13:00:00+07:00','applicable_time':'2026-10-01'},
    reproducibility_state='REPRODUCIBLE'
)
REF = dict(object_id='o1', object_type='document', source_reference='s1',
           authority_state='OFFICIAL', provenance_reference='p1', applicable_time='2026-10-01',
           knowledge_time='2026-10-09T13:00:00+07:00', version='v1', review_state='QUALIFIED')

class TestAdmissionReviewI0(unittest.TestCase):
    def check_denied(self, source=SOURCE, reference=REF):
        res = review_admission_candidate(source, reference)
        self.assertFalse(res.production_eligible)
        return res

    def test_self_declared_qualified_cannot_authorize(self):
        self.assertEqual(self.check_denied().state, 'REVIEW_REQUIRED')
    def test_prohibited_rejected(self):
        self.assertEqual(self.check_denied({**SOURCE,'admission_zone':'Z0_PROHIBITED'}).state, 'REJECTED')
    def test_research_only(self):
        self.assertEqual(self.check_denied({**SOURCE,'admission_zone':'Z1_RESEARCH_ONLY'}).state,'RESEARCH_ONLY')
    def test_derived_requires_lineage(self):
        self.assertEqual(self.check_denied({**SOURCE,'admission_zone':'Z3_DERIVED_OUTPUT'}).state,'HOLD')
    def test_unspecified_constraints_not_enough(self):
        self.assertIn('UNVERIFIED_CONSTRAINT:', self.check_denied({**SOURCE,'retention_constraint':'DEFINED'}).reasons[0])
    def test_mismatched_identity(self):
        self.assertEqual(self.check_denied(reference={**REF,'source_reference':'different'}).state,'HOLD')
    def test_bad_applicable_time(self):
        self.assertEqual(self.check_denied(reference={**REF,'applicable_time':'whenever'}).state,'HOLD')
    def test_missing_timezone_reference(self):
        self.assertEqual(self.check_denied(reference={**REF,'knowledge_time':'2026-10-09T13:00:00'}).state,'HOLD')
    def test_profiling_requires_review(self):
        self.assertIn('INDIVIDUAL_PROFILING',self.check_denied({**SOURCE,'individual_profiling':True}).reasons[0])
    def test_invalid_input_fails_closed(self):
        self.assertEqual(self.check_denied(None, REF).state,'HOLD')

if __name__=='__main__':
    unittest.main()
