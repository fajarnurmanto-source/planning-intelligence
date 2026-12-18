import unittest
from datetime import datetime, timedelta, timezone
from uuid import uuid4
from unittest.mock import Mock
from app.admission_persistence_i0 import resolve_candidate_snapshot, inspect_persisted_admission

V, U, A, E = [str(uuid4()) for _ in range(4)]
T = datetime(2026, 10, 10, 0, 0, tzinfo=timezone.utc)

def sample():
    a = {'id': A, 'document_version_id': V, 'source_unit_id': U,
         'assessment_state':'CANDIDATE_READY','admission_zone':'Z2_PRODUCTION_ADMITTED',
         'knowledge_time':T-timedelta(days=2),'recorded_at':T-timedelta(days=2),
         'applicable_from':T-timedelta(days=2), 'applicable_until':None}
    e = {'id':E,'assessment_id':A,'supersedes_adjudication_id':None,
         'decision':'APPROVED','knowledge_time':T-timedelta(days=1),
         'recorded_at':T-timedelta(days=1)}
    return a, e

def resolve(assessments, events, **kw):
    return resolve_candidate_snapshot(document_version_id=kw.get('v', V),
        source_unit_id=kw.get('u', U),use_time=kw.get('at',T),assessments=assessments,
        adjudications=events)

class TestI0PersistentGate(unittest.TestCase):
    def test_no_assessment(self):
        self.assertEqual(resolve([],[]).reasons, ('NO_ASSESSMENT',))
    def test_approved_is_not_verified(self):
        a,e=sample(); result=resolve([a],[e]); self.assertFalse(result.allowed)
        self.assertEqual(result.reasons, ('UNVERIFIED_APPROVAL_NOT_AUTHORITY',))
    def test_revocation_denied(self):
        a,e=sample(); e['decision']='REVOKED'; self.assertEqual(resolve([a],[e]).state,'REVOKED')
    def test_cross_source_denied(self):
        a,e=sample(); a['document_version_id']=str(uuid4())
        self.assertEqual(resolve([a],[e]).reasons,('CROSS_SOURCE_ASSESSMENT',))
    def test_other_assessment_event_denied(self):
        a,e=sample(); e['assessment_id']=str(uuid4())
        self.assertEqual(resolve([a],[e]).reasons,('CROSS_ASSESSMENT_ADJUDICATION',))
    def test_future_reviewer_not_visible(self):
        a,e=sample(); e['recorded_at']=T+timedelta(seconds=1)
        self.assertEqual(resolve([a],[e]).reasons,('NO_ADJUDICATION',))
    def test_future_assessment_not_visible(self):
        a,e=sample(); a['knowledge_time']=T+timedelta(seconds=1)
        self.assertEqual(resolve([a],[e]).reasons,('NO_APPLICABLE_ASSESSMENT',))
    def test_ambiguous_assessment_denied(self):
        a,e=sample(); a2=dict(a,id=str(uuid4()))
        self.assertEqual(resolve([a,a2],[e]).reasons,('AMBIGUOUS_ASSESSMENT',))
    def test_ambiguous_head_denied(self):
        a,e=sample(); e2=dict(e,id=str(uuid4()))
        self.assertEqual(resolve([a],[e,e2]).reasons,('AMBIGUOUS_ADJUDICATION_HEAD',))
    def test_research_not_authorized(self):
        a,e=sample(); a['admission_zone']='Z1_RESEARCH_ONLY'
        self.assertFalse(resolve([a],[e]).allowed)
    def test_prohibited_rejected(self):
        a,e=sample(); a['admission_zone']='Z0_PROHIBITED'
        self.assertEqual(resolve([a],[e]).state,'REJECTED')
    def test_naive_timestamp_denied(self):
        a,e=sample(); a['recorded_at']=datetime(2026,10,10)
        self.assertEqual(resolve([a],[e]).reasons,('ASSESSMENT_TIME_UNKNOWN',))
    def test_expired_assessment_denied(self):
        a,e=sample(); a['applicable_until']=T-timedelta(seconds=1)
        self.assertEqual(resolve([a],[e]).reasons,('NO_APPLICABLE_ASSESSMENT',))
    def test_invalid_id_denied(self):
        self.assertEqual(resolve([],[],v='oops').reasons,('INVALID_IDENTITY_OR_TIME',))
    def test_adapter_error_closed(self):
        s=Mock(); s.execute.side_effect=RuntimeError('database unavailable')
        self.assertEqual(inspect_persisted_admission(s, document_version_id=V,
            source_unit_id=U,use_time=T).reasons,('LEDGER_READ_FAILED',))
    def test_concurrent_revocation_supersedes(self):
        a,e=sample(); rev=dict(e,id=str(uuid4()),decision='REVOKED',
            supersedes_adjudication_id=E, recorded_at=T,knowledge_time=T)
        self.assertEqual(resolve([a],[e,rev]).state,'REVOKED')

if __name__=='__main__':unittest.main()
