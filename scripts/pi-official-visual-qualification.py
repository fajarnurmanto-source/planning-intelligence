"""Disposable public original qualification; logs metadata and selected phrase counts only."""
import hashlib,json,pathlib,subprocess,sys,re
tmp=pathlib.Path(sys.argv[1])
sources=[
    dict(id="BANTUL-KEPBUP-175-2025",url="https://jdih.bantulkab.go.id/resource/doc/public/produk_hukum/2025/keputusan-bupati-2025-175.pdf",page=1,expected_pages=10,phrases=["NOMOR 175 TAHUN 2025","PEMBENTUKAN TIM PENYUSUN PERUBAHAN RENCANA KERJA"],scan=False,reference="VISUAL_PREVIEW_SELECTED_PHRASES"),
    dict(id="BANTEN-PK-2022",url="https://dmsppid.bantenprov.go.id/upload/dms/16/esselon-iv-2022.pdf",page=3,expected_pages=None,phrases=["PERJANJIAN KINERJA","2022"],scan=True,reference="PUBLIC_SEARCH_PREVIEW_SELECTED_PHRASES_NOT_BYTE_PINNED"),
    dict(id="BADUNG-PK-2025",url="https://dislhk.badungkab.go.id/storage/files/5.PK%20Individu%20Bidang%20Pengawasan%20dan%20penegakan%20hukum%20lingkungan%20hidup.pdf",page=4,expected_pages=None,phrases=["PERJANJIAN KINERJA TAHUN 2025","PENGAWAS LINGKUNGAN HIDUP"],scan=True,reference="PUBLIC_SEARCH_PREVIEW_SELECTED_PHRASES_NOT_BYTE_PINNED"),
]

alternatives=[
    dict(id="TEMANGGUNG-DUKCAPIL-RENJA-2025",url="https://dindukcapil.temanggungkab.go.id/assets/dok_file/8_1723189459.pdf",page=4,expected_pages=81,phrases=["DAFTAR ISI","LANDASAN HUKUM"],scan=True,reference="PUBLIC_DOCUMENT_PREVIEW_SELECTED_PHRASES_NOT_BYTE_PINNED"),
    dict(id="TEMANGGUNG-DINKOPDAG-LKJIP-2025",url="https://smartcity.temanggungkab.go.id/assets/dok_file/12_1772595777.pdf",page=2,expected_pages=146,phrases=["KATA PENGANTAR","SISTEM AKUNTABILITAS KINERJA INSTANSI PEMERINTAH"],scan=True,reference="PUBLIC_DOCUMENT_PREVIEW_SELECTED_PHRASES_NOT_BYTE_PINNED"),
    dict(id="KUKAR-DP3A-PK-2025",url="https://sakip.kukarkab.go.id/uploads/dokumen/1747981003_IKI%20DP3A%202025.pdf",page=12,expected_pages=None,phrases=["PERJANJIAN KINERJA TAHUN 2025","KUTAI KARTANEGARA"],scan=True,reference="PUBLIC_SEARCH_PREVIEW_SELECTED_PHRASES_NOT_BYTE_PINNED")
]
strict=len(sys.argv)>2 and sys.argv[2]=="scan-fallback"
if strict:sources=alternatives

def run(args,timeout):
    return subprocess.run(args,stdout=subprocess.PIPE,stderr=subprocess.PIPE,timeout=timeout,check=False)
def norm(text):return ' '.join(text.upper().split())
receipts=[]
for s in sources:
    p=tmp/(s["id"]+".pdf")
    r=dict(id=s["id"],source_url=s["url"],reference=s["reference"],page=s["page"],state="EXTERNAL_SOURCE_HOLD")
    try:
        q=run(["curl","--fail","--silent","--show-error","--proto","=https","--connect-timeout","10","--max-time","45","--max-filesize","83886080","--output",str(p),"--write-out","%{http_code}",s["url"]],55)
        r.update(curl_exit=q.returncode,http=q.stdout.decode(errors="replace"))
        if q.returncode or r["http"]!="200" or not p.is_file():continue
        with p.open("rb") as fd:magic=fd.read(5)
        if magic!=b"%PDF-" or p.stat().st_size>83886080:r["state"]="SOURCE_FORMAT_HOLD";continue
        sha=hashlib.file_digest(p.open("rb"),"sha256").hexdigest().upper()
        r.update(sha256=sha,bytes=p.stat().st_size)
        info=run(["pdfinfo",str(p)],20)
        m=re.search(rb"(?m)^Pages:\s*(\d+)",info.stdout)
        if info.returncode or not m:r["state"]="PDFINFO_HOLD";continue
        pages=int(m.group(1));r["pages"]=pages
        if pages<s["page"] or pages>10000 or (s["expected_pages"] and pages!=s["expected_pages"]):r["state"]="REFERENCE_SCOPE_HOLD";continue
        q=run(["php","scripts/pi-page-acquisition.php",str(p),sha,str(pages),str(s["page"]),str(s["page"]),"1",str(s["page"]),"probe"],180)
        if q.returncode:r["state"]="ENGINE_EXECUTION_HOLD";continue
        d=json.loads(q.stdout)
        assert d["source_sha256"]==sha and d["numeric_admission"]==0 and d["production_admission"]=="DENIED"
        r.update(native_words=d["native_word_count"],route=d["state"],probe=d["image_probe_state"],image_objects=d["image_probe_page"],ocr_route=d["ocr_route"])
        if not d["ocr_catalogue"]:r["state"]="OCR_UNAVAILABLE_HOLD";continue
        words=norm(' '.join(x["text"] for x in d["ocr_catalogue"]["records"]))
        native=norm(' '.join(x["text"] for x in (d["native_catalogue"] or {}).get("records",[])))
        r["ocr_phrase_hits"]=sum(norm(x) in words for x in s["phrases"])
        r["native_phrase_hits"]=sum(norm(x) in native for x in s["phrases"])
        r["phrase_count"]=len(s["phrases"])
        if s["scan"] and (not r["image_objects"] or r["image_objects"]["substantial_image_objects"]<1):
            r["state"]="SCAN_OBJECT_NOT_CONFIRMED_HOLD";continue
        r["state"]="SELECTED_OCR_REFERENCE_PASS" if r["ocr_phrase_hits"]==r["phrase_count"] else "SELECTED_OCR_REFERENCE_HOLD"
        r["scan_classification"]="IMAGE_BEARING_NO_NATIVE_WORDS" if s["scan"] and r["native_words"]==0 else ("IMAGE_BEARING_NATIVE_VIEW_PRESENT" if s["scan"] else "NOT_SCAN_REFERENCE")
    except (OSError,ValueError,subprocess.TimeoutExpired):
        r["state"]="ACQUISITION_OR_REFERENCE_HOLD"
    finally:
        p.unlink(missing_ok=True);receipts.append(r)
        print("PI_OFFICIAL_VISUAL="+json.dumps(r,separators=(",",":")),flush=True)
    if strict and r["state"]=="SELECTED_OCR_REFERENCE_PASS" and r.get("scan_classification")=="IMAGE_BEARING_NO_NATIVE_WORDS":
        break
scan_passed=sum(x["state"]=="SELECTED_OCR_REFERENCE_PASS" and x.get("scan_classification")=="IMAGE_BEARING_NO_NATIVE_WORDS" for x in receipts)
print("PI_OFFICIAL_VISUAL_SUMMARY="+json.dumps({"samples":len(receipts),"passed":sum(x["state"]=="SELECTED_OCR_REFERENCE_PASS" for x in receipts),"scan_passed":scan_passed,"semantic_accuracy":"NOT_ASSESSED","numeric_admission":0,"production_admission":"DENIED"}),flush=True)
if strict and not scan_passed:sys.exit(1)
