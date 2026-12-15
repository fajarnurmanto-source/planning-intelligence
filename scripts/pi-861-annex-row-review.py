"""Bounded independent parser review of public-copy page 1675. Never decides legal applicability."""
import hashlib,json,os,re,subprocess,xml.etree.ElementTree as ET
from pathlib import Path
import pymupdf as fitz

URL="https://samsatwamena.id/download.php?id=19"
PIN="B27725B155A97797549059329FD9E0D46A4EA0578A89B58DBEEF72E2595C0CAD"
PAGE=1675
CODE=re.compile(r"(?<![\d.])2\s*\.?\s*11\s*\.?\s*11\s*\.?\s*2\s*\.?\s*01\s*\.?\s*0004(?![\d.])")
def digest(path):
    with path.open("rb") as f:return hashlib.file_digest(f,"sha256").hexdigest().upper()
def norm(s):return " ".join((s or "").split())
def sh(s):return hashlib.sha256(s.encode("utf8")).hexdigest().upper()
def run(args,t):return subprocess.run(args,capture_output=True,timeout=t,check=False)
def main():
    if os.environ.get("GITHUB_ACTIONS")!="true":raise SystemExit(2)
    root=Path(os.environ["RUNNER_TEMP"]).resolve(strict=True);pdf=root/"pi-861-annex-row.pdf"
    r={"schema":"PI_861_ANNEX_ROW_REVIEW_V1","instrument_id":"KMD-861-2026","source_url":URL,
       "source_sha256":None,"source_provenance":"PUBLIC_COPY_NOT_AUTHENTICATED","page":PAGE,"target_code":"2.11.11.2.01.0004",
       "state":"EXTERNAL_SOURCE_HOLD","rows":[],"primary_text_verified":False,
       "annex_code_membership":"NOT_VERIFIED","deactivation_status":"NOT_VERIFIED","legal_applicability":"NOT_ASSESSED",
       "numeric_admission":0,"production_admission":"DENIED"}
    try:
        q=run(["curl","--fail","--silent","--show-error","--proto","=https","--connect-timeout","15",
          "--max-time","120","--max-filesize",str(20*1024*1024),"--output",str(pdf),"--write-out","%{http_code}",URL],125)
        r.update(curl_exit=q.returncode,http=q.stdout.decode("ascii",errors="replace"))
        if q.returncode or r["http"]!="200" or not pdf.is_file():return
        r["source_sha256"]=digest(pdf)
        if r["source_sha256"]!=PIN:r["state"]="SOURCE_CHANGED_HOLD";return
        with fitz.open(pdf) as doc:
            if len(doc)!=2684:r["state"]="PDF_METADATA_HOLD";return
            p=doc[PAGE-1]
            r["physical_pages"]=len(doc);r["page_rotation"]=p.rotation
            q=run(["pdftotext","-f",str(PAGE),"-l",str(PAGE),"-bbox-layout",str(pdf),"-"],30)
            if q.returncode or len(q.stdout)>8*1024*1024:r["state"]="SECOND_PARSER_HOLD";return
            xml=ET.fromstring(q.stdout)
            pages=xml.findall(".//{*}page")
            if len(pages)!=1 or p.rotation!=0:r["state"]="PAGE_GEOMETRY_HOLD";return
            pp=pages[0]
            if abs(float(pp.attrib["width"])-p.rect.width)>1 or abs(float(pp.attrib["height"])-p.rect.height)>1:
                r["state"]="PAGE_GEOMETRY_HOLD";return
            words=[]
            for word in pp.findall(".//{*}word"):
                x0,y0,x1,y1=(float(word.attrib[k]) for k in ["xMin","yMin","xMax","yMax"])
                words.append(((x0+x1)/2,(y0+y1)/2,word.text or ""))
            r["second_parser_word_count"]=len(words)
            tables=p.find_tables().tables;r["table_count"]=len(tables)
            for ti,table in enumerate(tables,1):
                extracted=table.extract()
                if len(extracted)!=len(table.rows):continue
                for ri,(row,geometry) in enumerate(zip(extracted,table.rows),1):
                    if not CODE.search(norm(" ".join(str(c or "") for c in row))):continue
                    if len(row)!=len(geometry.cells) or len(row)>40:continue
                    cells=[]
                    for ci,(value,box) in enumerate(zip(row,geometry.cells),1):
                        native=norm(value)
                        if box is None:
                            cells.append({"column":ci,"state":"MERGED_OR_MISSING_CELL_HOLD","literal":native})
                            continue
                        x0,y0,x1,y1=box
                        # Preserve independent reading order from the Poppler
                        # XML; do not rearrange a mismatch to force parity.
                        other=norm(" ".join(t for x,y,t in words if x0<=x<x1 and y0<=y<y1))
                        cells.append({"column":ci,"bbox":[round(v,4) for v in box],"native_literal":native,
                          "poppler_literal":other,"native_sha256":sh(native),"poppler_sha256":sh(other),
                          "state":"EXACT_LITERAL_PARITY" if native==other else "PARSER_DIFFERENCE_HOLD"})
                    if len(r["rows"])<8:
                        r["rows"].append({"table":ti,"row":ri,"cells":cells,
                            "header_candidates":[[norm(c) for c in h] for h in extracted[:min(ri-1,3)]],
                            "all_cells_exact":all(c["state"]=="EXACT_LITERAL_PARITY" for c in cells)})
            r["state"]=("EXACT_SELECTED_ROW_LITERAL_PARITY_REVIEW_REQUIRED" if len(r["rows"])==1 and r["rows"][0]["all_cells_exact"]
                else "SELECTED_ROW_PARSER_OR_GEOMETRY_HOLD")
        if digest(pdf)!=PIN:r["state"]="SOURCE_CHANGED_HOLD";r["rows"]=[]
    except (OSError,ValueError,RuntimeError,ET.ParseError,subprocess.TimeoutExpired) as e:
        r["state"]="ACQUISITION_OR_INSPECTION_HOLD";r["error_type"]=type(e).__name__
    finally:
        pdf.unlink(missing_ok=True)
        (root/"pi-861-annex-row.json").write_text(json.dumps(r,ensure_ascii=False,indent=2),encoding="utf8")
        print("PI_861_ANNEX_ROW="+json.dumps(r,ensure_ascii=False),flush=True)
if __name__=="__main__":main()
