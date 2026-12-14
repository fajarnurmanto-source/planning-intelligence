"""Bounded discovery of official DOCX structures, not normative evidence.
Only named public publication pages and their direct official attachments.
Do not follow redirects, crawl linked pages or redistribute document contents."""
import json,subprocess,sys,hashlib,zipfile,io,re,time
import xml.etree.ElementTree as ET
from html.parser import HTMLParser
from urllib.parse import urlsplit
from pathlib import Path
root=Path(sys.argv[1])
publications=[
 ('UK-SUPPLY','https://www.gov.uk/government/publications/supply-estimates-guidance-manual'),
 ('UK-EM','https://www.gov.uk/government/publications/explanatory-memorandum-template-and-guidance'),
 ('UK-PLAYBOOK','https://www.gov.uk/government/publications/the-sourcing-and-consultancy-playbooks'),
 ('UK-NSIP','https://www.gov.uk/guidance/nationally-significant-infrastructure-projects-advice-on-the-preparation-and-submission-of-application-documents'),
 ('UK-CANVASS','https://www.gov.uk/government/consultations/proposals-for-the-reform-of-the-annual-canvass'),
 ('UK-NSI-FORMS','https://www.gov.uk/government/publications/national-security-and-investment-notification-service-mandatory-voluntary-and-retrospective-forms'),
 ('UK-MPM-FRAMEWORK','https://www.gov.uk/government/publications/managing-public-money-framework-documents'),
 ('UK-GREEN-BOOK','https://www.gov.uk/government/publications/the-green-book-templates-and-support-material'),
 ('UK-DFE-RESEARCH','https://www.gov.uk/government/publications/research-reports-guide-and-template'),
 ('UK-GIGABIT','https://www.gov.uk/government/publications/project-gigabit-supporting-document-templates'),
 ('UK-RESTART','https://www.gov.uk/government/publications/restart-provider-guidance')]
class Links(HTMLParser):
    def __init__(self):super().__init__();self.urls=[]
    def handle_starttag(self,tag,attrs):
        if tag!='a':return
        href=dict(attrs).get('href','');u=urlsplit(href)
        if u.scheme=='https' and u.netloc=='assets.publishing.service.gov.uk' and u.path.lower().endswith('.docx') and not u.query and not u.fragment and href not in self.urls:self.urls.append(href)
W='{http://schemas.openxmlformats.org/wordprocessingml/2006/main}'
def preflight(url):
    q=subprocess.run(['curl','-fsS','--proto','=https','--connect-timeout','5','--max-time','15','--max-filesize','2000000',url],capture_output=True,timeout=20)
    if q.returncode or not q.stdout or len(q.stdout)>2000000:return {'state':'PREFLIGHT_TRANSPORT_HOLD'}
    raw=q.stdout;pin=hashlib.sha256(raw).hexdigest().upper()
    try:
        with zipfile.ZipFile(io.BytesIO(raw)) as z:
            if len(z.infolist())>4096 or len(set(z.namelist()))!=len(z.namelist()):raise ValueError('ZIP_SCOPE_HOLD')
            info=z.getinfo('word/document.xml')
            if not 0<info.file_size<=4000000:raise ValueError('XML_SCOPE_HOLD')
            xml=z.read(info)
            if re.search(rb'<!\s*(DOCTYPE|ENTITY)\b',xml,re.I):raise ValueError('XML_UNSAFE_HOLD')
            tree=ET.fromstring(xml)
            nested=0;table_notes=0;stack=[(tree,0,0)]
            while stack:
                element,depth,level=stack.pop()
                if depth>128:raise ValueError('XML_DEPTH_HOLD')
                if element.tag in (W+'del',W+'txbxContent'):continue
                if element.tag==W+'tbl':
                    level+=1
                    if level>12:raise ValueError('NESTING_SCOPE_HOLD')
                    if level>1:nested+=1
                if level and element.tag==W+'footnoteReference':table_notes+=1
                stack.extend((child,depth+1,level) for child in element)
            return {'state':'FEATURE_NOMINATED' if nested or table_notes else 'NO_SELECTED_FEATURE','source_sha256':pin,'bytes':len(raw),'nested_tables':nested,'table_note_refs':table_notes}
    except (ValueError,KeyError,zipfile.BadZipFile,ET.ParseError) as e:
        return {'state':'PREFLIGHT_FORMAT_HOLD','source_sha256':pin,'reason':str(e)[:120]}
# Prioritize actual research and technical indicator documents for T17.
# These are named publication indexes, not a generic crawl.
if '--table-notes' in sys.argv:
    publications=[
      ('UK-EVAL-INDICATORS','https://www.gov.uk/government/publications/evaluation-task-force-output-and-outcome-indicators-march-2025'),
      ('UK-RESEARCH-IMPACT','https://www.gov.uk/government/publications/research-impact-framework'),
      ('UK-BODY-EVIDENCE','https://www.gov.uk/government/publications/body-confidence-a-rapid-evidence-assessment-of-the-literature'),
      ('UK-DATA-CONSULT','https://www.gov.uk/government/consultations/better-use-of-data-in-government'),
      ('UK-IA-TEMPLATE','https://www.gov.uk/government/publications/impact-assessment-template-for-government-policies'),
      ('UK-ROUTEMAP','https://www.gov.uk/government/publications/project-routemap-templates')]
observations=[];started=time.monotonic();screened=0;preflight_bytes=0

for source,page in publications:
    r=subprocess.run(['curl','--fail','--silent','--show-error','--proto','=https','--connect-timeout','10','--max-time','30','--max-filesize','4000000',page],capture_output=True,timeout=40)
    if r.returncode:
        print('PI_DOCX_DISCOVERY='+json.dumps({'publication':page,'state':'INDEX_HOLD'}),flush=True);continue
    h=Links();h.feed(r.stdout.decode('utf8',errors='replace'))
    print('PI_DOCX_INDEX_RECEIPT='+json.dumps({'publication':page,'direct_docx_links':len(h.urls),'selected_links':min(12,len(h.urls)),'state':'DIRECT_ATTACHMENTS_OBSERVED' if h.urls else 'NO_DIRECT_DOCX_ATTACHMENT'}),flush=True)
    for i,url in enumerate(h.urls[:12],1):
        if screened>=40 or preflight_bytes>=16000000 or time.monotonic()-started>150:break
        try:receipt=preflight(url)
        except subprocess.TimeoutExpired:receipt={'state':'PREFLIGHT_TIMEOUT_HOLD'}
        screened+=1;preflight_bytes+=receipt.get('bytes',0)
        print('PI_DOCX_FEATURE_PREFLIGHT='+json.dumps({'publication':page,'url':url,**receipt}),flush=True)
        if receipt['state']!='FEATURE_NOMINATED':continue
        if '--table-notes' in sys.argv and not receipt.get('table_note_refs'):continue
        q=subprocess.run([sys.executable,'scripts/pi-real-structural-office-review.py',str(root),source+'-'+str(i),url],capture_output=True,timeout=100)
        lines=q.stdout.decode('utf8',errors='replace').splitlines()
        line=next((l for l in lines if l.startswith('PI_REAL_NESTED_FOOTNOTE_REVIEW=')),None)
        if line:
            d=json.loads(line.split('=',1)[1]);d['publication_url']=page;d['process_exit']=q.returncode
            if d.get('source_sha256')!=receipt.get('source_sha256'):d['state']='PREFLIGHT_SOURCE_DRIFT_HOLD';d['nested_cells']=0;d['table_note_references']=0
        else:d={'source_id':source+'-'+str(i),'publication_url':page,'url':url,'state':'PROCESS_HOLD','process_exit':q.returncode}
        observations.append(d);print('PI_DOCX_DISCOVERY='+json.dumps(d,ensure_ascii=False),flush=True)
    if '--table-notes' in sys.argv and any(x.get('table_note_references',0)>0 and x.get('explicit_note_ids')==x.get('exact_note_ids') and x.get('state','').startswith('EXACT_') for x in observations):break
    if any(x.get('nested_cells',0)>0 and x.get('nested_cells')==x.get('exact_nested_cells') and x.get('state','').startswith('EXACT_') for x in observations) and any(x.get('table_note_references',0)>0 and x.get('explicit_note_ids')==x.get('exact_note_ids') and x.get('state','').startswith('EXACT_') for x in observations):break
print('PI_DOCX_DISCOVERY_SUMMARY='+json.dumps({'preflight_screened':screened,'preflight_bytes':preflight_bytes,'attempts':len(observations),'nested_feature_positive':sum(x.get('nested_cells',0)>0 and x.get('nested_cells')==x.get('exact_nested_cells') and x.get('state','').startswith('EXACT_') for x in observations),'table_note_positive':sum(x.get('table_note_references',0)>0 and x.get('explicit_note_ids')==x.get('exact_note_ids') and x.get('state','').startswith('EXACT_') for x in observations),'numeric_admission':0,'production_admission':'DENIED'}),flush=True)
