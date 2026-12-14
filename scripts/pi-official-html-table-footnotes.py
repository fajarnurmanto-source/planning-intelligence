"""Independent official HTML table footnote QA. Only explicit local reciprocal links."""
import hashlib,json,subprocess,sys,re
from pathlib import Path
from html.parser import HTMLParser
from urllib.parse import unquote
url="https://www.gov.uk/government/publications/dsit-research-and-development-plans-to-2029-to-2030/dsit-research-and-development-rd-plans-to-20292030"
p=Path(sys.argv[1])/"official-dsit-table-footnotes.html"
out={"source":url,"numeric_admission":0,"production_admission":"DENIED","scope":"OFFICIAL_HTML_ONLY_NOT_DOCX"}
class Parser(HTMLParser):
    def __init__(self):
        super().__init__(convert_charrefs=True);self.stack=[];self.ids={};self.links=[]
    def handle_starttag(self,tag,attrs):
        a=dict(attrs);node=(tag,a.get("id",""))
        if node[1]:self.ids.setdefault(node[1],[]).append(tag)
        if tag=="a" and a.get("href","").startswith("#"):
            self.links.append((unquote(a["href"][1:]),node[1],tuple(self.stack)))
        if tag not in ("area","base","br","col","embed","hr","img","input","link","meta","param","source","track","wbr"):self.stack.append(node)
    def handle_startendtag(self,tag,attrs):
        self.handle_starttag(tag,attrs)
        if self.stack and self.stack[-1][0]==tag:self.stack.pop()
    def handle_endtag(self,tag):
        for i in range(len(self.stack)-1,-1,-1):
            if self.stack[i][0]==tag:
                del self.stack[i:];break
try:
    q=subprocess.run(["curl","-fsS","--proto","=https","--connect-timeout","10","--max-time","45","--max-filesize","8000000","-o",str(p),url],capture_output=True,timeout=55)
    if q.returncode:raise ValueError("SOURCE_ACQUISITION_HOLD")
    raw=p.read_bytes();pin=hashlib.sha256(raw).hexdigest().upper();out["source_sha256"]=pin
    parser=Parser();parser.feed(raw.decode("utf8"))
    ref=[]
    for target,id,stack in parser.links:
        tags={tag for tag,_ in stack}
        if not ("table" in tags and tags.intersection({"td","th"})):continue
        if not re.fullmatch(r"(?:fn[:_-]|footnote[:_-]?)[A-Za-z0-9_-]{1,80}",target,re.I):continue
        id=id or next((v for tag,v in reversed(stack) if tag=="sup" and v),"")
        if not id or len(parser.ids.get(id,[]))!=1 or parser.ids.get(target)!=["li"]:continue
        backs=[1 for dest,_,parents in parser.links if dest==id and ("li",target) in parents]
        if len(backs)==1:ref.append((target,id))
    code='require "laravel/vendor/autoload.php";echo json_encode((new App\\Services\\Pi\\Development\\HtmlTableFootnoteReview)->review($argv[1],$argv[2]),JSON_THROW_ON_ERROR);'
    q=subprocess.run(["php","-r",code,"--",str(p),pin],capture_output=True,timeout=40)
    if q.returncode:raise ValueError("PRODUCT_REVIEW_HOLD:"+q.stderr.decode(errors="replace")[:160])
    d=json.loads(q.stdout);got=[(x["target_id"],x["reference_id"]) for x in d["references"]]
    out.update(independent_references=len(ref),product_references=len(got),holds=len(d["holds"]),reference_pairs=got)
    if not ref or sorted(ref)!=sorted(got) or d["source_sha256"]!=pin or d["numeric_admission"]!=0 or d["production_admission"]!="DENIED" or hashlib.sha256(p.read_bytes()).hexdigest().upper()!=pin:raise ValueError("EXPLICIT_REFERENCE_PARITY_HOLD")
    out["state"]="EXACT_OFFICIAL_HTML_TABLE_FOOTNOTE_REFERENCE_PASS"
except (OSError,ValueError,RuntimeError,subprocess.TimeoutExpired) as e:out.update(state="HOLD",reason=str(e)[:180])
finally:
    p.unlink(missing_ok=True)
    print("PI_OFFICIAL_HTML_TABLE_FOOTNOTES="+json.dumps(out),flush=True)
