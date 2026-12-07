"""Replay structural comparison against pre-existing frozen references (no generation)."""
from pathlib import Path
import hashlib,json,sys
root=Path(sys.argv[1]) if len(sys.argv)>1 else Path(__file__).parent
failed=False
for name in ['jateng','sumedang']:
 refpath=root/(name+'-reference.json');ref=json.loads(refpath.read_text(encoding='utf-8-sig'))
 raw=root/(name+'.html')
 if hashlib.sha256(raw.read_bytes()).hexdigest().upper()!=ref['source_sha256']:raise SystemExit('SOURCE_PIN_HOLD')
 pred=json.loads((root/(name+'-prediction.json')).read_text(encoding='utf-8-sig'))
 assert pred['source_sha256']==ref['source_sha256'] and pred['numeric_admission']==0 and pred['production_admission']=='DENIED'
 actual={r['locator']:r for r in pred['records']};assert len(actual)==len(pred['records'])
 counts={'expected':len(ref['expected']),'exact':0,'missing':0,'mismatch':0}
 for e in ref['expected']:
  a=actual.get(e['locator']);state='missing' if a is None else 'exact' if a['text_sha256']==e['text_sha256'] and all(a['metadata'][k]==e[k] for k in ['row_start','row_end','column_start','column_end']) else 'mismatch';counts[state]+=1
 result={'source_sha256':ref['source_sha256'],'reference_sha256':hashlib.sha256(refpath.read_bytes()).hexdigest().upper(),'state':'SELECTED_SCOPE_PASS' if counts['exact']==counts['expected'] else 'HOLD','counts':counts,'acquired_records':len(actual),'table_holds':pred.get('table_holds',[]),'numeric_admission':0,'production_admission':'DENIED'}
 failed|=result['state']!='SELECTED_SCOPE_PASS';(root/(name+'-structure-result.json')).write_text(json.dumps(result,indent=2)+'\n')
 print(name,json.dumps(result))
if failed:raise SystemExit(1)
