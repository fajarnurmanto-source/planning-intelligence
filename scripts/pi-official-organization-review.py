"""Bounded official legal organization evidence probe; no legal admission."""
import hashlib,json,re,subprocess,sys
from pathlib import Path
root=Path(sys.argv[1])
sources=[
 ("PERWAL-37-2023","https://jdih.jogjakota.go.id/asset/naskah/2023pw3405037.pdf"),
 ("PERWAL-17-2024","https://jdih.jogjakota.go.id/asset/naskah/2024pw3405017.pdf"),
]
for name,url in sources:
    p=root/(name+".pdf")
    out={"source":name,"url":url,"state":"ACQUISITION_HOLD","legal_applicability":"NOT_ASSESSED","identity":"NOT_ESTABLISHED","numeric_admission":0,"production_admission":"DENIED"}
    try:
        r=subprocess.run(["curl","-fsS","--proto","=https","--connect-timeout","10","--max-time","60","--max-filesize","20971520","-o",str(p),url],capture_output=True,timeout=70)
        if r.returncode or not p.is_file():raise ValueError("SOURCE_HOLD")
        import fitz,pdfplumber
        with p.open("rb") as f:pin=hashlib.file_digest(f,"sha256").hexdigest().upper()
        out["source_sha256"]=pin
        expected={"PERWAL-37-2023":"61B52344D4B9DCA63EBFA817E02A77C1CCE73FA65A9ECB332C186DB31CD3D433",
                  "PERWAL-17-2024":"4CB7D8CE3476C3F43A3070E1C856345A524E4CBEF2FB84A98649FE3C2D3CD5F9"}
        if pin!=expected[name]:raise ValueError("PREVIOUS_OFFICIAL_BYTE_PIN_DRIFT")
        matches=[];clauses=[]
        patterns={
          "ORGANIZATION_FORM":r"\bDinas\s+Lingkungan\s+Hidup\b",
          "AMENDMENT_REFERENCE":r"\bPeraturan\s+Wali\s+Kota\s+Yogyakarta\s+Nomor\s+37\s+Tahun\s+2023\b",
          "COMMENCEMENT":r"\b(?:mulai\s+berlaku\s+pada\s+tanggal\s+diundangkan|mulai\s+berlaku\s+pada\s+tanggal\s+\d{1,2}\s+[A-Za-z]+\s+20\d{2})\b",
          "PROMULGATION":r"\bDiundangkan\s+di\s+Yogyakarta\s+pada\s+tanggal\s+\d{1,2}\s+[A-Za-z]+\s+20\d{2}\b"}
        def normalized(t):return " ".join(t.split())

        with fitz.open(p) as doc,pdfplumber.open(p) as ref:
            out["physical_pages"]=len(doc)
            for i in range(min(64,len(doc))):
                a=doc[i].get_text("text");b=ref.pages[i].extract_text() or ""
                for kind,regex in patterns.items():
                    ma=list(re.finditer(regex,normalized(a),re.I))
                    mb=list(re.finditer(regex,normalized(b),re.I))
                    for m in ma:
                        literal=m.group(0)
                        if sum(x.group(0).casefold()==literal.casefold() for x in ma)!=1 or sum(x.group(0).casefold()==literal.casefold() for x in mb)!=1:continue
                        clauses.append({"page":i+1,"kind":kind,"literal":literal,"native_text_sha256":hashlib.sha256(a.encode()).hexdigest().upper(),"independent_text_sha256":hashlib.sha256(b.encode()).hexdigest().upper(),"state":"DUAL_PARSER_LITERAL_ONLY"})
                pattern=r"\bDinas\s+Lingkungan\s+Hidup\b"
                if re.search(pattern,a,re.I) and re.search(pattern,b,re.I):
                    matches.append({"page":i+1,"native_text_sha256":hashlib.sha256(a.encode()).hexdigest().upper(),"independent_text_sha256":hashlib.sha256(b.encode()).hexdigest().upper(),"literal":"Dinas Lingkungan Hidup"})
        with p.open("rb") as f:
            if hashlib.file_digest(f,"sha256").hexdigest().upper()!=pin:raise ValueError("SOURCE_DRIFT")
        out.update(state="DUAL_PARSER_ORGANIZATION_LITERAL_HINT" if matches else "NO_SELECTED_LITERAL_MATCH",references=matches,clause_candidates=clauses,source_pin="PREVIOUSLY_OBSERVED_OFFICIAL_BYTES",scope="FIRST_64_PHYSICAL_PAGES")
    except (OSError,ValueError,RuntimeError,subprocess.TimeoutExpired) as e:
        out["reason"]=str(e)[:160]
    finally:
        p.unlink(missing_ok=True)
        print("PI_OFFICIAL_ORGANIZATION_REVIEW="+json.dumps(out),flush=True)
