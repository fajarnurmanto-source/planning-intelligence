"""Bounded discovery of official DOCX structures, not normative evidence.
Only named public publication pages and their direct official attachments.
Do not follow redirects, crawl linked pages or redistribute document contents."""
import json,subprocess,sys
from html.parser import HTMLParser
from urllib.parse import urlsplit
from pathlib import Path
root=Path(sys.argv[1])
publications=[
 ('UK-SUPPLY','https://www.gov.uk/government/publications/supply-estimates-guidance-manual'),
 ('UK-EM','https://www.gov.uk/government/publications/explanatory-memorandum-template-and-guidance'),
 ('UK-PLAYBOOK','https://www.gov.uk/government/publications/the-sourcing-and-consultancy-playbooks'),
 ('UK-NSIP','https://www.gov.uk/guidance/nationally-significant-infrastructure-projects-advice-on-the-preparation-and-submission-of-application-documents'),
 ('UK-CANVASS','https://www.gov.uk/government/consultations/proposals-for-the-reform-of-the-annual-canvass')]
class Links(HTMLParser):
    def __init__(self):super().__init__();self.urls=[]
    def handle_starttag(self,tag,attrs):
        if tag!='a':return
        href=dict(attrs).get('href','');u=urlsplit(href)
        if u.scheme=='https' and u.netloc=='assets.publishing.service.gov.uk' and u.path.lower().endswith('.docx') and not u.query and not u.fragment and href not in self.urls:self.urls.append(href)
observations=[]
for source,page in publications:
    r=subprocess.run(['curl','--fail','--silent','--show-error','--proto','=https','--connect-timeout','10','--max-time','30','--max-filesize','4000000',page],capture_output=True,timeout=40)
    if r.returncode:
        print('PI_DOCX_DISCOVERY='+json.dumps({'publication':page,'state':'INDEX_HOLD'}),flush=True);continue
    h=Links();h.feed(r.stdout.decode('utf8',errors='replace'))
    print('PI_DOCX_INDEX_RECEIPT='+json.dumps({'publication':page,'direct_docx_links':len(h.urls),'selected_links':min(3,len(h.urls)),'state':'DIRECT_ATTACHMENTS_OBSERVED' if h.urls else 'NO_DIRECT_DOCX_ATTACHMENT'}),flush=True)
    for i,url in enumerate(h.urls[:3],1):
        q=subprocess.run([sys.executable,'scripts/pi-real-structural-office-review.py',str(root),source+'-'+str(i),url],capture_output=True,timeout=100)
        lines=q.stdout.decode('utf8',errors='replace').splitlines()
        line=next((l for l in lines if l.startswith('PI_REAL_NESTED_FOOTNOTE_REVIEW=')),None)
        if line:
            d=json.loads(line.split('=',1)[1]);d['publication_url']=page;d['process_exit']=q.returncode
        else:d={'source_id':source+'-'+str(i),'publication_url':page,'url':url,'state':'PROCESS_HOLD','process_exit':q.returncode}
        observations.append(d);print('PI_DOCX_DISCOVERY='+json.dumps(d,ensure_ascii=False),flush=True)
    if any(x.get('nested_cells',0)>0 and x.get('nested_cells')==x.get('exact_nested_cells') and x.get('state','').startswith('EXACT_') for x in observations) and any(x.get('table_note_references',0)>0 and x.get('explicit_note_ids')==x.get('exact_note_ids') and x.get('state','').startswith('EXACT_') for x in observations):break
print('PI_DOCX_DISCOVERY_SUMMARY='+json.dumps({'attempts':len(observations),'nested_feature_positive':sum(x.get('nested_cells',0)>0 and x.get('nested_cells')==x.get('exact_nested_cells') and x.get('state','').startswith('EXACT_') for x in observations),'table_note_positive':sum(x.get('table_note_references',0)>0 and x.get('explicit_note_ids')==x.get('exact_note_ids') and x.get('state','').startswith('EXACT_') for x in observations),'numeric_admission':0,'production_admission':'DENIED'}),flush=True)
