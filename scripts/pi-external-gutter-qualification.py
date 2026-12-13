"""External CC0 reference fixture; fictional data, no official numeric admission."""
import json,subprocess,sys
from pathlib import Path
import fitz,pdfplumber
from importlib import util
root=Path(sys.argv[1])
spec=util.spec_from_file_location("grid",Path(__file__).resolve().parents[1]/"laravel/scripts/pi-pdf-native-grid-candidate.py")
grid=util.module_from_spec(spec);spec.loader.exec_module(grid)
p=root/"external-borderless-cc0.pdf"
url="https://pdfplumber.dev/samples/borderless-table.pdf"
out={"source":url,"category":"EXTERNAL_CC0_FICTIONAL_QA_FIXTURE","numeric_admission":0,"production_admission":"DENIED"}
expected=[["Segment","Q1 2026","Q2 2026","Q3 2026","Change Q/Q"],
["Industrial sensors","12,480","13,115","14,002","6.8%"],
["Consumer devices","8,930","8,412","8,775","4.3%"],
["Software licences","3,210","3,560","3,905","9.7%"],
["Field services","2,145","2,098","2,260","7.7%"],
["Spare parts","1,602","1,688","1,701","0.8%"],
["Total revenue","28,367","28,873","30,643","6.1%"]]
try:
    q=subprocess.run(["curl","-fsS","--proto","=https","--connect-timeout","10","--max-time","30","--max-filesize","2000000","-o",str(p),url],capture_output=True,timeout=40)
    if q.returncode:raise ValueError("EXTERNAL_FIXTURE_ACQUISITION_HOLD")
    pin=grid.sha(p);out["source_sha256"]=pin
    clip=[50,118,590,250]
    with pdfplumber.open(p) as doc:
        region=doc.pages[0].crop(clip)
        # Independently derive the gutters from pdfminer word coordinates.
        ws=region.extract_words()
        def cuts(lo,hi,spans,gap):
            right=None;edges=[lo]
            for a,b in sorted(spans):
                if right is not None and a-right>=gap:edges.append((right+a)/2)
                right=b if right is None else max(right,b)
            return edges+[hi]
        xs=cuts(clip[0],clip[2],[(w["x0"],w["x1"]) for w in ws],8)
        ys=cuts(clip[1],clip[3],[(w["top"],w["bottom"]) for w in ws],1.5)
        ref=region.extract_table({"vertical_strategy":"explicit","horizontal_strategy":"explicit","explicit_vertical_lines":xs,"explicit_horizontal_lines":ys})
        if ref!=expected:raise ValueError("EXTERNAL_INDEPENDENT_REFERENCE_MISMATCH")
    c=grid.candidate(p,1,pin,clip,True);t=c["tables"][0]
    native=[["" for _ in range(t["columns"])] for _ in range(t["rows"])]
    for cell in t["cells"]:native[cell["r"]][cell["c"]]=" ".join(w["text"] for w in cell["words"])
    if native!=expected or t["warnings"] or c["numeric_admission"]!=0 or c["replacement_authorized"]:raise ValueError("EXTERNAL_NATIVE_PARITY_HOLD")
    out.update(state="EXACT_EXTERNAL_GUTTER_REFERENCE_PASS",rows=7,columns=5,exact_cells=35,physical_page=1,clip=clip,semantic_admission="NONE")
except (ValueError,OSError,subprocess.TimeoutExpired) as e:out.update(state="HOLD",reason=str(e)[:160])
finally:
    p.unlink(missing_ok=True)
    print("PI_EXTERNAL_GUTTER_QA="+json.dumps(out),flush=True)
if out["state"]!="EXACT_EXTERNAL_GUTTER_REFERENCE_PASS":sys.exit(1)
