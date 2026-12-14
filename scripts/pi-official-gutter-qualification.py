"""Official statistical PDF, selected unruled table-body scope, no admission."""
import json,subprocess,sys
from pathlib import Path
from importlib import util
import fitz,pdfplumber
from pdfplumber.utils.exceptions import PdfminerException
root=Path(sys.argv[1]);p=root/"ons-official-gutter.pdf"
url="https://cy.ons.gov.uk/peoplepopulationandcommunity/populationandmigration/populationprojections/bulletins/subnationalpopulationprojectionsforengland/2014basedprojections/pdf"
spec=util.spec_from_file_location("grid",Path(__file__).resolve().parents[1]/"laravel/scripts/pi-pdf-native-grid-candidate.py")
grid=util.module_from_spec(spec);spec.loader.exec_module(grid)
# Frozen transcription of selected Table 2 body, physical page 5, from
# published PDF image/text, excludes header and England row with rules.
expected=[
["London","13.7","10.4","3.2","-7.0","10.2"],
["East","8.9","3.2","5.7","3.1","2.5"],
["South East","8.1","3.0","5.2","2.8","2.3"],
["South West","7.3","1.3","5.9","4.1","1.8"],
["East Midlands","6.7","2.5","4.2","1.0","3.2"],
["West Midlands","5.9","3.7","2.2","-0.8","3.1"],
["Yorkshire and The Humber","4.6","2.9","1.8","-1.1","2.9"],
["North West","3.9","2.6","1.3","-0.7","2.0"],
["North East","3.1","1.2","1.9","-0.6","2.5"]]
out={"source":url,"category":"OFFICIAL_PUBLISHED_STATISTICS_SELECTED_UNRULED_BODY","physical_page":5,"table":2,"full_table_structure":"NOT_ASSESSED","numeric_admission":0,"production_admission":"DENIED"}
try:
    q=subprocess.run(["curl","-fsS","--proto","=https","--connect-timeout","10","--max-time","45","--max-filesize","10000000","-o",str(p),url],capture_output=True,timeout=55)
    if q.returncode:raise ValueError("SOURCE_ACQUISITION_HOLD")
    pin=grid.sha(p);out["source_sha256"]=pin
    with pdfplumber.open(p) as doc:
        if len(doc.pages)!=10:raise ValueError("PHYSICAL_PAGE_SCOPE_HOLD")
        page=doc.pages[4]
        clip=[.080*page.width,.129*page.height,.925*page.width,.346*page.height]
        out["clip"]=clip
        region=page.crop(clip)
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
        if ref!=expected:
            out.update(independent_rows=len(ref or []),independent_columns=len(xs)-1)
            raise ValueError("INDEPENDENT_REFERENCE_MISMATCH")
    c=grid.candidate(p,5,pin,clip,True);t=c["tables"][0]
    native=[["" for _ in range(t["columns"])] for _ in range(t["rows"])]
    for cell in t["cells"]:native[cell["r"]][cell["c"]]=" ".join(w["text"] for w in cell["words"])
    if native!=expected or t["warnings"] or c["numeric_admission"]!=0 or c["replacement_authorized"]:raise ValueError("NATIVE_PARITY_HOLD")
    out.update(state="EXACT_OFFICIAL_UNRULED_BODY_REFERENCE_PASS",rows=9,columns=6,exact_cells=54)
except (ValueError,OSError,RuntimeError,IndexError,PdfminerException,subprocess.TimeoutExpired) as e:out.update(state="HOLD",reason=str(e)[:180])
finally:
    p.unlink(missing_ok=True)
    print("PI_OFFICIAL_GUTTER_QA="+json.dumps(out),flush=True)
