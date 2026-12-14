"""Feature-first distinct official financial originals; exact selected physical cell parity only."""
import hashlib,json,pathlib,re,subprocess,sys
import fitz,pdfplumber
from pdfminer.pdfparser import PDFSyntaxError
from pdfminer.pdfexceptions import PDFException
from pdfplumber.utils.exceptions import PdfminerException
root=pathlib.Path(sys.argv[1])
def norm(v):return ' '.join((v or '').split())
def php(code,*args):
    p=subprocess.run(['php','-d','memory_limit=256M','-r','require "laravel/vendor/autoload.php"; '+code,'--',*map(str,args)],capture_output=True,timeout=60)
    if p.returncode or len(p.stdout)>24000000:raise ValueError('PHP_SERVICE_HOLD')
    return json.loads(p.stdout)
def split_amount_feature_first(path,pin,doc):
    """Screen the pinned original for a visible split shape before table extraction.
    Never join based on proximity alone. Dual-parser same-cell literal evidence is mandatory."""
    first=re.compile(r"-?\d{1,3}(?:\.\d{3})*,\Z")
    second=re.compile(r"\d{2}\Z")
    literal=re.compile(r"[ \t]*-?\d{1,3}(?:\.\d{3})*,[ \t]*\r?\n[ \t]*\d{2}[ \t]*\Z")
    nominated=[];scanned=0;raw_pairs=0;exact=[];checked=0
    for i in range(min(len(doc),1600)):
        page=doc[i];scanned+=1
        if page.rotation:continue
        words=page.get_text("words")
        if len(words)>15000:continue
        prefixes=[w for w in words if first.fullmatch(w[4])]
        if not prefixes:continue
        suffixes=[w for w in words if second.fullmatch(w[4])]
        nearby=[(a,b) for a in prefixes for b in suffixes
                if 0<=b[1]-a[1]<=32 and b[1]-a[1]>=2 and b[0]<=a[2]+12 and b[2]>=a[0]-12]
        if nearby:
            raw_pairs+=len(nearby);nominated.append(i+1)
        if len(nominated)>=24:break
    with pdfplumber.open(path) as independent:
        for n in nominated:
            refs=independent.pages[n-1].find_tables()
            for nt in doc[n-1].find_tables().tables[:12]:
                checked+=1
                matches=[t for t in refs if max(abs(a-b) for a,b in zip(nt.bbox,t.bbox))<=2]
                if len(matches)!=1:continue
                pt=matches[0];a=nt.extract();b=pt.extract()
                if len(a)!=len(b):continue
                for ri,row in enumerate(b):
                    if len(row)!=len(a[ri]):continue
                    for ci,raw in enumerate(row):
                        if not isinstance(raw,str) or not literal.fullmatch(raw):continue
                        other=a[ri][ci]
                        if not isinstance(other,str) or not literal.fullmatch(other) or norm(raw)!=norm(other):continue
                        box=pt.rows[ri].cells[ci];nbox=nt.rows[ri].cells[ci]
                        if box is None or nbox is None or max(abs(x-y) for x,y in zip(box,nbox))>2:continue
                        check=php('$r=(new App\\Services\\Pi\\Development\\MultilineFiscalTableReconstructor)->reviewSplitCellLiteral($argv[1]);echo json_encode($r,JSON_THROW_ON_ERROR);',raw)
                        if check['state']!='SPLIT_CELL_LITERAL_REVIEW_REQUIRED' or check['numeric_admission']!=0 or check['production_admission']!='DENIED':continue
                        exact.append({"page":n,"row":ri+1,"column":ci+1,"bbox":list(box),"raw_sha256":check["raw_sha256"],"state":"EXACT_DUAL_PARSER_SPLIT_CELL_CANDIDATE"})
                        if len(exact)>=8:break
                    if len(exact)>=8:break
                if len(exact)>=8:break
            if len(exact)>=8:break
    return {"pages_screened":scanned,"maximum_pages":1600,"nominated_pages":nominated,"raw_proximity_pairs":raw_pairs,"tables_checked":checked,"exact_physical_candidates":exact,"row_binding":"NOT_ESTABLISHED","numeric_admission":0,"production_admission":"DENIED"}

def selected_wrap_review(path,pin,doc,page_no,expected):
    """Freeze visible two-line literals before parser comparison.
    Match independent physical cells, not just page text or an inferred join."""
    out={"page":page_no,"expected_cells":len(expected),"matches":[],"holds":[],"numeric_admission":0,"production_admission":"DENIED"}
    if not 1<=page_no<=len(doc):raise ValueError("SELECTED_PAGE_SCOPE_HOLD")
    def pieces(raw):
        if not isinstance(raw,str):return None
        parts=[p.strip() for p in raw.strip().splitlines()]
        return tuple(parts) if len(parts)==2 and all(parts) else None
    def cells(tables):
        result=[]
        for ti,t in enumerate(tables[:12],1):
            rows=t.extract()
            if len(rows)>200 or any(len(r)>100 for r in rows):continue
            for ri,row in enumerate(rows):
                for ci,v in enumerate(row):
                    box=t.rows[ri].cells[ci]
                    parts=pieces(v)
                    if box is not None and parts is not None:
                        result.append((parts,box,ti,ri+1,ci+1,v))
        return result
    native=cells(doc[page_no-1].find_tables().tables)
    with pdfplumber.open(path) as pdf:
        independent=cells(pdf.pages[page_no-1].find_tables())
    for parts in expected:
        parts=tuple(parts)
        aa=[a for a in native if a[0]==parts]
        bb=[b for b in independent if b[0]==parts]
        pair=[(a,b) for a in aa for b in bb if max(abs(x-y) for x,y in zip(a[1],b[1]))<=2]
        if len(pair)!=1:
            out["holds"].append({"parts":parts,"native_count":len(aa),"independent_count":len(bb),"geometry_matches":len(pair)});continue
        a,b=pair[0]
        check=php('$r=(new App\\Services\\Pi\\Development\\MultilineFiscalTableReconstructor)->reviewSplitCellLiteral($argv[1]);echo json_encode($r,JSON_THROW_ON_ERROR);',b[5])
        if check["state"]!="SPLIT_CELL_LITERAL_REVIEW_REQUIRED" or check["joined_literal_candidate"]!="".join(parts) or check["numeric_admission"]!=0 or check["production_admission"]!="DENIED":
            out["holds"].append({"parts":parts,"reason":"ENGINE_LITERAL_HOLD"});continue
        out["matches"].append({"parts":parts,"candidate":check["joined_literal_candidate"],"native_locator":a[2:5],"independent_locator":b[2:5],"bbox":list(b[1]),"raw_sha256":check["raw_sha256"],"row_binding":"NOT_ESTABLISHED"})
    out["state"]="EXACT_SELECTED_VISUAL_WRAP_PARITY" if out["matches"] else "NO_SELECTED_WRAP_PARITY"
    return out

selected={
 'DIY-DLHK-RENJA-2023':(72,[["4.383.20","0"],["65.000.00","0"],["23.421.3","00"],["45.135.16","0.000"],["42.796.1","32.929"]]),
 'KALTARA-DISHUB-RENSTRA':(107,[["605.963",".019,00"],["515.000.0","00,00"],["700.000.0","00,00"],["1.050.000",".000,00"],["1.000.000",".000,00"],["96.479.6","45,00"],["75.000.000",",00"]])
}
sources=[
 ('DIY-DLHK-RENJA-2023','https://dlhk.jogjaprov.go.id/wp-content/uploads/2023/10/Renja-DLHK-2023_compressed_compressed.pdf'),
 ('KALTARA-DISHUB-RENSTRA','https://e-sakip.kaltaraprov.go.id/storage/file/sakip/191-renstra-2026%2820260228130746%29.pdf'),
 ('BANTUL-CALK-2024','https://ppid.bantulkab.go.id/wp-content/uploads/2025/06/CaLK-2024-audit.pdf'),
 ('ACEH-TANBUN-LK-2024','https://distanbun.acehprov.go.id/media/2025.06/2025_-_laporan_keuangan_audited_2024_tanbun1.pdf'),
 ('EKON-LK-2024','https://ppid.ekon.go.id/source/informasi/LK%20Audited%20EKON%202024_68abf6e923ace1756100329.pdf')]
pins={
 'DIY-DLHK-RENJA-2023':'863F66C6A2F72A8B72063768F4CB53BC81B8FE820B3074254EF249516AA5517B',
 'KALTARA-DISHUB-RENSTRA':'53D91A2965AA1500510E4D3369A8D0F661833518D3E49ABCBF5552CA6C70B11F'}
selected_results={}
for id,url in sources:
    p=root/(id+'.pdf');out={'source_id':id,'source_url':url,'numeric_admission':0,'production_admission':'DENIED'}
    try:
        q=subprocess.run(['curl','-fsS','--proto','=https','--connect-timeout','8','--max-time','45','--max-filesize','40000000','-o',str(p),url],capture_output=True,timeout=55)
        if q.returncode:raise ValueError('ACQUISITION_HOLD')
        pin=hashlib.file_digest(p.open('rb'),'sha256').hexdigest().upper()
        out['source_sha256']=pin
        if id in pins and pin!=pins[id]:raise ValueError('PINNED_OFFICIAL_SOURCE_DRIFT_HOLD')
        with fitz.open(p) as d:
            out['physical_pages']=len(d)
            if len(d)>1600:raise ValueError('DOCUMENT_PAGE_LIMIT')
            if id in selected:
                n,expected=selected[id]
                out['selected_wrap']=selected_wrap_review(p,pin,d,n,expected)
            else:out['result']=split_amount_feature_first(p,pin,d)
        if hashlib.file_digest(p.open('rb'),'sha256').hexdigest().upper()!=pin:raise ValueError('SOURCE_DRIFT_HOLD')
        out['state']='EXACT_SELECTED_SPLIT_CELL_MATCH' if out.get('selected_wrap',{}).get('matches') or out.get('result',{}).get('exact_physical_candidates') else 'NO_SELECTED_POSITIVE'
    except (OSError,ValueError,RuntimeError,IndexError,PDFException,PDFSyntaxError,PdfminerException,subprocess.TimeoutExpired) as e:out.update(state='HOLD',reason=('INDEPENDENT_PDF_PARSER_HOLD:' if isinstance(e,(PDFException,PDFSyntaxError,PdfminerException)) else '')+str(e)[:160])
    finally:
        p.unlink(missing_ok=True)
        print('PI_OFFICIAL_SPLIT_AMOUNT='+json.dumps(out),flush=True)
    if id in selected:selected_results[id]=out
    if id not in selected and out.get('state')=='EXACT_SELECTED_SPLIT_CELL_MATCH':break

# A successful job requires the two pinned positive controls, not just absence of crashes.
for id,(page,expected) in selected.items():
    review=selected_results.get(id,{}).get('selected_wrap',{})
    if len(review.get('matches',[]))!=len(expected) or review.get('holds'):
        raise SystemExit('PINNED_OFFICIAL_SPLIT_CELL_ACCEPTANCE_HOLD:'+id)
print('PI_PINNED_OFFICIAL_SPLIT_CELL_ACCEPTANCE=12/12_PASS',flush=True)
