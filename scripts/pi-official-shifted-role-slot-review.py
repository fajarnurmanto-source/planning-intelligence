"""Qualify actual shifted numeric text against explicit physical role slots.
The independent parser must match header and body geometry and literals.
This is not proof of identical whole-table schemas or legal identity."""
import hashlib,importlib.util,json,subprocess,sys
from pathlib import Path
import fitz,pdfplumber
from pdfplumber.utils.exceptions import PdfminerException
root=Path(sys.argv[1])
spec=importlib.util.spec_from_file_location("native_grid",Path(__file__).resolve().parents[1]/"laravel/scripts/pi-pdf-native-grid-candidate.py")
worker=importlib.util.module_from_spec(spec);spec.loader.exec_module(worker)
sources=[
 ("LUMAJANG-LKJ","https://sakip.lumajangkab.go.id/sakip/dlh/2026/lkj-2025-dlh-pokinpdf.pdf","41B13C4DDF9FEDD2F1FB524F7D2B217370BD4A36FA022330B0F1CF4AB52313CB",[37,38,47,48,49,53]),
 ("BANTUL-LRA","https://dkukmpp.bantulkab.go.id/storage/dkukmpp/document/190/LRA-2024.pdf","F90840438C9A6ED71BA3AB2FDBEC53B6E5ABD02D660416FC331D6BB327AA3B29",[1]),
 ("YOG-EVAL","https://lingkunganhidup.jogjakota.go.id/resources/download/eval-hasil-renja-2024-161.pdf","CB3FB9AE6A82EC806B27F6DB6357E1813C5104B5D4D834A4D02648E21B16E2A0",[2,3,4,5,6,7]),
 ("YOG-RENSTRA","https://lingkunganhidup.jogjakota.go.id/resources/download/narasi-renstra-kuning-354.pdf","836241DC4E412AC0798ECA3F9471F1B54A0A7A8F7B85CD7F4ACDEF9B30F895DD",[90,91,95,101])]
def norm(s):return " ".join((s or "").split())
def match(box,a):return max(abs(x-y) for x,y in zip(box,a))<=2
total=0
for sid,url,pin,pages in sources:
    path=root/(sid+"-shifted-role.pdf")
    out={"source_id":sid,"source_url":url,"source_sha256":pin,"matches":[],"holds":[],"numeric_admission":0,"production_admission":"DENIED"}
    try:
        q=subprocess.run(["curl","-fsS","--proto","=https","--connect-timeout","8","--max-time","35","--max-filesize","40000000","-o",str(path),url],capture_output=True,timeout=45)
        if q.returncode:raise ValueError("ACQUISITION_HOLD")
        if worker.sha(path)!=pin:raise ValueError("SOURCE_PIN_HOLD")
        with fitz.open(path) as doc,pdfplumber.open(path) as ref:
            for n in pages:
                if n>len(doc) or doc[n-1].rotation:continue
                try:
                    d=worker.candidate(path,n,pin)
                    if not d["tables"]:continue
                    code='require "laravel/vendor/autoload.php";$d=json_decode(stream_get_contents(STDIN),true,64,JSON_THROW_ON_ERROR);$out=[];foreach($d["tables"] as $i=>$t)$out[]=App\\Services\\Pi\\Development\\NativeGridCandidateContract::reviewShiftedRoleSlots($t,$d["physical_page"],$i+1);echo json_encode($out,JSON_THROW_ON_ERROR);'
                    q=subprocess.run(["php","-r",code],input=json.dumps(d).encode(),capture_output=True,timeout=30)
                    if q.returncode:raise ValueError("NATIVE_CONTRACT_HOLD")
                    result=json.loads(q.stdout)
                    rp=ref.pages[n-1]
                    try:
                        cells=[]
                        for t in rp.find_tables()[:12]:
                            for i,row in enumerate(t.extract()):
                                for j,v in enumerate(row):
                                    box=t.rows[i].cells[j]
                                    if box and norm(v):cells.append((box,norm(v),i+1,j+1))
                        for table in result:
                            if table["numeric_admission"]!=0 or table["production_admission"]!="DENIED":raise ValueError("ADMISSION_HOLD")
                            for c in table["candidates"]:
                                a=[v for v in cells if match(c["header_bbox"],v[0]) and norm(c["header_literal"])==v[1]]
                                b=[v for v in cells if match(c["cell_bbox"],v[0]) and c["literal"]==v[1]]
                                if len(a)!=1 or len(b)!=1 or a[0][3]!=b[0][3]:continue
                                def glyph_extents(box,literal):
                                    chars=[x for x in rp.chars if x["text"].strip() and box[0]<=((x["x0"]+x["x1"])/2)<=box[2] and box[1]<=((x["top"]+x["bottom"])/2)<=box[3]]
                                    if not chars or "".join(x["text"] for x in sorted(chars,key=lambda x:x["x0"]))!="".join(literal.split()):return None
                                    return [min(x["x0"] for x in chars),max(x["x1"] for x in chars)]
                                h=glyph_extents(a[0][0],a[0][1]);w=glyph_extents(b[0][0],b[0][1])
                                if h is None or w is None:continue
                                delta=(sum(w)-sum(h))/2
                                if abs(delta)<3 or abs(delta-c["horizontal_center_shift_points"])>2:continue
                                out["matches"].append({"page":n,"candidate":c,"independent_header_row":a[0][2],"independent_body_row":b[0][2],"independent_column":a[0][3],"independent_shift_points":delta,"state":"EXACT_SELECTED_ROLE_SLOT_TEXT_SHIFT"})
                                if len(out["matches"])>=8:break
                            if len(out["matches"])>=8:break
                    finally:rp.close()
                except (ValueError,RuntimeError,IndexError,PdfminerException,subprocess.TimeoutExpired) as e:out["holds"].append({"page":n,"reason":str(e)[:120]})
                if len(out["matches"])>=8:break
        if worker.sha(path)!=pin:raise ValueError("SOURCE_DRIFT_HOLD")
        out["state"]="EXACT_SELECTED_ROLE_SLOT_TEXT_SHIFT" if out["matches"] else "NO_POSITIVE_SELECTED"
    except (OSError,ValueError,RuntimeError,PdfminerException,subprocess.TimeoutExpired) as e:
        out.update(state="HOLD",reason=str(e)[:160],matches=[])
    finally:
        path.unlink(missing_ok=True)
        print("PI_OFFICIAL_SHIFTED_ROLE_SLOT="+json.dumps(out,ensure_ascii=False),flush=True)
    total+=len(out["matches"])
    if total>=8:break
print("PI_OFFICIAL_SHIFTED_ROLE_SLOT_TOTAL="+str(total),flush=True)
