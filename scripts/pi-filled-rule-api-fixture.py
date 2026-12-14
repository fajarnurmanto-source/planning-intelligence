"""Select a pinned official original containing a valid filled-rule candidate.
The prior held archive observation is a controlled transport fixture, not a
claim that a previous production extractor failed on this specific page."""
import hashlib,importlib.util,json,subprocess,sys
from pathlib import Path
import fitz,pdfplumber
from pdfplumber.utils.exceptions import PdfminerException

root=Path(sys.argv[1])
spec=importlib.util.spec_from_file_location("native_grid",Path(__file__).resolve().parents[1]/"laravel/scripts/pi-pdf-native-grid-candidate.py")
worker=importlib.util.module_from_spec(spec);spec.loader.exec_module(worker)
sources=[
 ("RENJA","https://lingkunganhidup.jogjakota.go.id/resources/download/renja-kuning-355.pdf","4BF584C0C53680AE2DB7543EBC5B3603654951DD4C75ACAB82AA80AACF514901",range(50,59)),
 ("DIY","https://dlhk.jogjaprov.go.id/wp-content/uploads/2023/10/Renja-DLHK-2023_compressed_compressed.pdf","863F66C6A2F72A8B72063768F4CB53BC81B8FE820B3074254EF249516AA5517B",range(69,74)),
 ("LUMAJANG","https://sakip.lumajangkab.go.id/sakip/dlh/2026/lkj-2025-dlh-pokinpdf.pdf","41B13C4DDF9FEDD2F1FB524F7D2B217370BD4A36FA022330B0F1CF4AB52313CB",[47,48,49,53]),
 ("KALTARA","https://e-sakip.kaltaraprov.go.id/storage/file/sakip/191-renstra-2026%2820260228130746%29.pdf","53D91A2965AA1500510E4D3369A8D0F661833518D3E49ABCBF5552CA6C70B11F",[103,104,107]),
 ("YOG-SIM","https://lingkunganhidup.jogjakota.go.id/resources/download/sim-pelaporan-dlh-2025-256.pdf","CA113A624F743478591DEB46C612CBAB33FEF8EEA745AAAC46A7FB92E3A46BE3",range(1,6))]
def norm(v):return " ".join((v or "").split())
selected=None
for sid,url,pin,pages in sources:
    path=root/"filled-rule-api-original.pdf"
    try:
        q=subprocess.run(["curl","-fsS","--proto","=https","--connect-timeout","8","--max-time","35","--max-filesize","40000000","-o",str(path),url],capture_output=True,timeout=45)
        if q.returncode:raise ValueError("ACQUISITION_HOLD")
        if worker.sha(path)!=pin:raise ValueError("SOURCE_PIN_HOLD")
        with fitz.open(path) as doc,pdfplumber.open(path) as ref:
            for n in pages:
                if n>len(doc) or doc[n-1].rotation or not worker.filled_rule_segments(doc[n-1]):continue
                try:
                    d=worker.candidate(path,n,pin,filled_rules=True)
                    if not d["tables"]:continue
                    # Verify the same PHP geometry contract used by the API
                    # before choosing a test fixture.
                    code='require "laravel/vendor/autoload.php";$d=json_decode(stream_get_contents(STDIN),true,64,JSON_THROW_ON_ERROR);App\\Services\\Pi\\Development\\NativeGridCandidateContract::validateFilledRuleMode($d,true);foreach($d["tables"] as $i=>$t)App\\Services\\Pi\\Development\\NativeGridCandidateContract::validate($t,$d["physical_page"],$i+1);'
                    q=subprocess.run(["php","-r",code],input=json.dumps(d).encode(),capture_output=True,timeout=25)
                    if q.returncode:continue
                    rp=ref.pages[n-1];physical=[]
                    for table in rp.find_tables()[:12]:
                        for i,row in enumerate(table.extract()):
                            for j,v in enumerate(row):
                                box=table.rows[i].cells[j]
                                if box is not None and norm(v):physical.append((box,norm(v)))
                    cells=[c for t in d["tables"] for c in t["cells"]]
                    if len(cells)*len(physical)>3000000:continue
                    exact=0
                    for c in cells:
                        v=norm(" ".join(w["text"] for w in c["words"]))
                        if v and sum(v==lit and max(abs(x-y) for x,y in zip(c["bbox"],box))<=2 for box,lit in physical)==1:exact+=1
                    rp.close()
                    if not exact:continue
                    selected={"source_id":sid,"source_url":url,"sha":pin,"physical_pages":len(doc),"page":n,"tables":len(d["tables"]),"cells":len(cells),"exact_selected_nonempty_cells":exact,"segments":d["filled_rule_supplement"]["segment_count"]}
                    break
                except (ValueError,RuntimeError,IndexError,PdfminerException) as e:
                    print("PI_FILLED_RULE_PAGE_HOLD="+json.dumps({"source":sid,"page":n,"reason":str(e)[:120]}),flush=True)
        if selected:break
    except (OSError,ValueError,RuntimeError,PdfminerException,subprocess.TimeoutExpired) as e:
        print("PI_FILLED_RULE_SOURCE_HOLD="+json.dumps({"source":sid,"reason":str(e)[:120]}),flush=True)
    path.unlink(missing_ok=True)
if not selected:raise SystemExit("NO_PINNED_OFFICIAL_FILLED_RULE_API_FIXTURE")
(root/"filled-rule-api-receipt.json").write_text(json.dumps(selected),encoding="utf8")
print("PI_FILLED_RULE_OFFICIAL_FIXTURE="+json.dumps(selected),flush=True)
