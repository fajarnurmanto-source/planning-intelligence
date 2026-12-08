"""Read-only benchmark of exact official PDFs, not a semantic acceptance test.
Each engine runs in a fresh process, stores one page at a time, and is monitored
for peak sampled process-tree RSS. No model inference, no source mutation."""
import argparse, collections, hashlib, json, math, os, re, subprocess, sys, time, unicodedata
from pathlib import Path

def sha(path):
    with path.open("rb") as f:return hashlib.file_digest(f,"sha256").hexdigest().upper()

def require(ok,why):
    if not ok:raise RuntimeError(why)

def lines(path):
    with path.open(encoding="utf8") as f:
        for line in f:yield json.loads(line)

def pages_poppler(source,count,out):
    target=out/"poppler.txt"
    subprocess.run(["pdftotext","-layout","-enc","UTF-8",str(source),str(target)],check=True,timeout=180)
    # Read form-feed separators incrementally, never the entire document.
    pending=""
    with target.open(encoding="utf8",newline="") as f:
        while chunk:=f.read(65536):
            parts=(pending+chunk).split("\f")
            pending=parts.pop()
            yield from parts
            require(len(pending)<=4*1024*1024,"PAGE_TEXT_LIMIT")
    require(not pending.strip(),"MISSING_PAGE_SEPARATOR")
    target.unlink()

def native_pages(engine,source,count,out):
    if engine=="mupdf":
        import fitz
        with fitz.open(source) as d:
            require(len(d)==count,"PAGE_COUNT")
            for p in d:yield p.get_text()
    elif engine=="pdfium":
        import pypdfium2 as pdf
        d=pdf.PdfDocument(str(source))
        try:
            require(len(d)==count,"PAGE_COUNT")
            for i in range(count):
                p=d[i]
                try:
                    t=p.get_textpage()
                    try:yield t.get_text_bounded()
                    finally:t.close()
                finally:p.close()
        finally:d.close()
    else:yield from pages_poppler(source,count,out)

def raster(engine,source,count,out,samples):
    from PIL import Image
    results=[]
    if engine=="mupdf":
        import fitz
        with fitz.open(source) as d:
            for n in samples:
                t=time.perf_counter();pix=d[n-1].get_pixmap(dpi=150,alpha=False)
                results.append({"page":n,"width":pix.width,"height":pix.height,"seconds":round(time.perf_counter()-t,4)})
                del pix
    elif engine=="pdfium":
        import pypdfium2 as pdf
        d=pdf.PdfDocument(str(source))
        try:
            for n in samples:
                t=time.perf_counter();p=d[n-1]
                try:
                    bitmap=p.render(scale=150/72)
                    try:results.append({"page":n,"width":bitmap.width,"height":bitmap.height,"seconds":round(time.perf_counter()-t,4)})
                    finally:bitmap.close()
                finally:p.close()
        finally:d.close()
    else:
        for n in samples:
            t=time.perf_counter();prefix=out/"render"
            subprocess.run(["pdftoppm","-f",str(n),"-l",str(n),"-r","150","-singlefile",str(source),str(prefix)],check=True,timeout=90)
            ppm=prefix.with_suffix(".ppm")
            with Image.open(ppm) as im:
                im.load();results.append({"page":n,"width":im.width,"height":im.height,"seconds":round(time.perf_counter()-t,4)})
            ppm.unlink()
    return results

def full_raster(engine,source,count,out):
    """All physical pages, common RGB24 materialization, no accumulated bitmaps.
    Rolling pixel digest proves the bytes were consumed, not cross-engine pixel equality."""
    dpi=150;limit=50_000_000;rolling=hashlib.sha256();pixels=0;largest=0
    dims=out/"dimensions.jsonl"
    def record(n,w,h,raw,log):
        nonlocal pixels,largest
        require(0<w*h<=limit and len(raw)==w*h*3,"RGB_SCOPE")
        rolling.update(f"{n}:{w}:{h}:".encode("ascii"));rolling.update(raw)
        pixels+=w*h;largest=max(largest,len(raw))
        log.write(json.dumps({"page":n,"width":w,"height":h},separators=(",",":"))+"\n")
    with dims.open("w",encoding="utf8",newline="\n") as log:
        if engine=="mupdf":
            import fitz
            with fitz.open(source) as doc:
                require(len(doc)==count,"PAGE_COUNT")
                for n,p in enumerate(doc,1):
                    r=p.rect
                    require(math.ceil(r.width*dpi/72)*math.ceil(r.height*dpi/72)<=limit,"PIXEL_SCOPE")
                    pix=p.get_pixmap(dpi=dpi,colorspace=fitz.csRGB,alpha=False)
                    raw=pix.samples
                    record(n,pix.width,pix.height,raw,log)
                    del raw,pix,p
        elif engine=="pdfium":
            import pypdfium2 as pdf
            doc=pdf.PdfDocument(str(source))
            try:
                require(len(doc)==count,"PAGE_COUNT")
                for i in range(count):
                    p=doc[i]
                    try:
                        w,h=p.get_size()
                        require(math.ceil(w*dpi/72)*math.ceil(h*dpi/72)<=limit,"PIXEL_SCOPE")
                        bitmap=p.render(scale=dpi/72,force_bitmap_format=pdf.raw.FPDFBitmap_BGR,rev_byteorder=True)
                        try:
                            image=bitmap.to_pil()
                            rgb=image.convert("RGB")
                            try:
                                raw=rgb.tobytes()
                                record(i+1,rgb.width,rgb.height,raw,log)
                                del raw
                            finally:
                                rgb.close();image.close()
                        finally:bitmap.close()
                    finally:p.close()
            finally:doc.close()
        else:raise RuntimeError("FULL_RASTER_ENGINE_SCOPE")
    require(sum(1 for _ in lines(dims))==count,"FULL_RASTER_COVERAGE")
    return {"pages":count,"dpi":dpi,"format":"RGB24","pixels":pixels,"rgb_bytes_processed":pixels*3,
        "largest_page_rgb_bytes":largest,"pixel_stream_sha256":rolling.hexdigest().upper(),
        "retained_bitmaps":0,"scope":"render plus RGB byte materialization and rolling SHA256; no OCR or semantic admission"}

def worker(engine,source,count,out,mode):
    out.mkdir(parents=True,exist_ok=True)
    start=time.perf_counter()
    if mode=="native":
        total=0;nonempty=0;n=0
        with (out/"pages.jsonl").open("w",encoding="utf8",newline="\n") as f:
            for n,text in enumerate(native_pages(engine,source,count,out),1):
                require(n<=count and len(text)<=4*1024*1024,"PAGE_SCOPE_OR_SIZE")
                total+=len(text);nonempty+=bool(text.strip())
                f.write(json.dumps({"page":n,"text":text},ensure_ascii=False,separators=(",",":"))+"\n")
        require(n==count,"INCOMPLETE_PAGE_COVERAGE")
        data={"pages":n,"nonempty_pages":nonempty,"characters":total,"output_bytes":(out/"pages.jsonl").stat().st_size}
    elif mode=="full-raster":
        data=full_raster(engine,source,count,out)
    else:
        samples=sorted(set([1,2,count//4,count//2,3*count//4,count-1,count]+([101,112] if count==124 else [])))
        data={"dpi":150,"samples":raster(engine,source,count,out,samples)}
    data["seconds"]=round(time.perf_counter()-start,3)
    (out/"receipt.json").write_text(json.dumps(data,indent=2),encoding="utf8")

def measure(engine,source,count,out,mode):
    import psutil
    start=time.monotonic()
    p=subprocess.Popen([sys.executable,__file__,"worker",engine,str(source),str(count),str(out),mode])
    peak=0
    try:
        proc=psutil.Process(p.pid)
        while p.poll() is None:
            try:
                rss=0
                for child in [proc]+proc.children(recursive=True):
                    try:rss+=child.memory_info().rss
                    except (psutil.NoSuchProcess,psutil.AccessDenied):pass
                peak=max(peak,rss)
            except psutil.NoSuchProcess:pass
            if time.monotonic()-start>(480 if mode=="full-raster" else 300):raise RuntimeError("ENGINE_TIMEOUT")
            time.sleep(.05)
        require(p.returncode==0,"ENGINE_EXIT")
    finally:
        if p.poll() is None:p.kill();p.wait()
    receipt=json.loads((out/"receipt.json").read_text(encoding="utf8"))
    receipt["peak_sampled_tree_rss_mib"]=round(peak/1024**2,2)
    receipt["elapsed_process_seconds"]=round(time.monotonic()-start,3)
    return receipt

def tokens(text):
    return collections.Counter(re.findall(r"\S+",unicodedata.normalize("NFKC",text).casefold()))

def compare(a,b,count):
    exact=0;nonempty_disagreement=0;overlap=0;total_a=0;total_b=0;n=0
    for x,y in zip(lines(a),lines(b),strict=True):
        n+=1;require(x["page"]==y["page"]==n,"COMPARE_SCOPE")
        u,v=tokens(x["text"]),tokens(y["text"])
        exact+=u==v;nonempty_disagreement+=bool(u)!=bool(v)
        overlap+=sum((u&v).values());total_a+=sum(u.values());total_b+=sum(v.values())
    require(n==count,"COMPARE_COVERAGE")
    return {"equal_token_bag_pages":exact,"nonempty_disagreement_pages":nonempty_disagreement,
            "token_bag_dice":round(2*overlap/max(1,total_a+total_b),6),"basis":"agreement only, neither engine is ground truth"}

def main():
    p=argparse.ArgumentParser()
    p.add_argument("source",type=Path);p.add_argument("sha");p.add_argument("pages",type=int);p.add_argument("out",type=Path)
    a=p.parse_args();require(a.source.is_file() and not a.source.is_symlink() and sha(a.source)==a.sha,"SOURCE_PIN")
    require(1<=a.pages<=10000,"PAGE_LIMIT")
    a.out.mkdir(parents=True,exist_ok=False)
    engines=["mupdf","pdfium","poppler"];results={}
    for engine in engines:
        results[engine]={}
        for mode in (["native","raster","full-raster"] if engine in ("mupdf","pdfium") and a.pages>=1000 else ["native","raster"]):
            result=measure(engine,a.source,a.pages,a.out/engine/mode,mode)
            results[engine][mode]=result
            print("PI_LARGE_PDF_MEASURE="+json.dumps({"engine":engine,"mode":mode,"physical_pages":a.pages,**result}),flush=True)
    comparisons={}
    for engine in ["mupdf","pdfium"]:
        comparisons[engine+"_vs_poppler"]=compare(a.out/engine/"native/pages.jsonl",a.out/"poppler/native/pages.jsonl",a.pages)
    if a.pages>=1000:
        differences=0;max_delta=0;n=0
        for x,y in zip(lines(a.out/"mupdf/full-raster/dimensions.jsonl"),lines(a.out/"pdfium/full-raster/dimensions.jsonl"),strict=True):
            n+=1;require(x["page"]==y["page"]==n,"RASTER_COMPARE_SCOPE")
            delta=max(abs(x["width"]-y["width"]),abs(x["height"]-y["height"]))
            differences+=delta!=0;max_delta=max(max_delta,delta)
        require(n==a.pages,"RASTER_COMPARE_COVERAGE")
        comparisons["full_raster_dimensions"]={"pages":n,"different_dimensions_pages":differences,"max_dimension_delta_pixels":max_delta,
            "basis":"dimension agreement only, no OCR or visual correctness admission"}
    require(sha(a.source)==a.sha,"SOURCE_CHANGED")
    import fitz,importlib.metadata as md
    receipt={"state":"MEASURED_NOT_SEMANTIC_ADMISSION","source_sha256":a.sha,"source_bytes":a.source.stat().st_size,"physical_pages":a.pages,"versions":{"mupdf":fitz.VersionBind,"pdfium":md.version("pypdfium2"),"poppler":subprocess.run(["pdftotext","-v"],capture_output=True,text=True).stderr.splitlines()[0]},"results":results,"comparisons":comparisons,"scope":"full native text extraction; sampled raster plus full RGB raster for MuPDF/PDFium on 1000+ page sources; no OCR, model or table accuracy claims"}
    (a.out/"summary.json").write_text(json.dumps(receipt,indent=2),encoding="utf8")
    print("PI_LARGE_PDF_BENCHMARK="+json.dumps(receipt),flush=True)
if __name__=="__main__":
    if len(sys.argv)>1 and sys.argv[1]=="worker":worker(sys.argv[2],Path(sys.argv[3]),int(sys.argv[4]),Path(sys.argv[5]),sys.argv[6])
    else:main()
