"""End-to-end PDF physical-cell positive and negative controls (synthetic QA)."""
import hashlib,json,re,subprocess,sys
from pathlib import Path
import fitz,pdfplumber
p=Path(sys.argv[1])/"pi-split-cell-control.pdf"
expected=[["Uraian","Anggaran"],["A","1.234,\n56"],["B","-2.000,\n07"],["C","1.234,56"],["D","1.234,\n5"]]
try:
    with fitz.open() as d:
        page=d.new_page(width=400,height=400)
        for x in [40,180,360]:page.draw_line((x,40),(x,290),width=1)
        for y in range(40,291,50):page.draw_line((40,y),(360,y),width=1)
        for i,row in enumerate(expected):
            for j,raw in enumerate(row):
                for k,line in enumerate(raw.split("\n")):
                    page.insert_text(([50,190][j],55+i*50+15*k),line,fontsize=10)
        d.save(p)
    with p.open("rb") as f:pin=hashlib.file_digest(f,"sha256").hexdigest().upper()
    with fitz.open(p) as d,pdfplumber.open(p) as ref:
        native=d[0].find_tables().tables;independent=ref.pages[0].find_tables()
        assert len(native)==len(independent)==1
        a=native[0].extract();b=independent[0].extract()
        assert a==b==expected,(a,b)
        for ri,row in enumerate(b):
            for ci,raw in enumerate(row):
                x=native[0].rows[ri].cells[ci];y=independent[0].rows[ri].cells[ci]
                assert x and y and max(abs(u-v) for u,v in zip(x,y))<=2
        results=[]
        for ri,joined in [(1,"1.234,56"),(2,"-2.000,07"),(3,None),(4,None)]:
            raw=b[ri][1]
            code='require "laravel/vendor/autoload.php"; $r=(new App\\Services\\Pi\\Development\\MultilineFiscalTableReconstructor)->reviewSplitCellLiteral($argv[1]);echo json_encode($r,JSON_THROW_ON_ERROR);'
            q=subprocess.run(["php","-r",code,"--",raw],capture_output=True,timeout=20,check=True)
            r=json.loads(q.stdout)
            assert r["joined_literal_candidate"]==joined and r["numeric_admission"]==0 and r["production_admission"]=="DENIED" and r["row_binding"]=="NOT_ESTABLISHED"
            assert r["state"]==("SPLIT_CELL_LITERAL_REVIEW_REQUIRED" if joined is not None else "SPLIT_CELL_LITERAL_HOLD")
            results.append({"row":ri+1,"column":2,"expected_candidate":joined,"state":r["state"]})
    with p.open("rb") as f:assert hashlib.file_digest(f,"sha256").hexdigest().upper()==pin
    print("PI_SPLIT_CELL_END_TO_END="+json.dumps({"state":"SYNTHETIC_PHYSICAL_PDF_DUAL_PARSER_PASS","source_sha256":pin,"exact_cells":10,"positive_controls":2,"negative_controls":2,"results":results,"official_source":False,"numeric_admission":0,"production_admission":"DENIED"}),flush=True)
finally:
    p.unlink(missing_ok=True)
