"""Bounded native PDF geometry candidate; no inference, OCR, or semantic admission.
Original PDF bytes and original physical-page locator are mandatory."""
import argparse,hashlib,json,math,re,sys
from pathlib import Path
import fitz
def sha(p):
    with p.open("rb") as f:return hashlib.file_digest(f,"sha256").hexdigest().upper()
def require(condition,code):
    if not condition:raise ValueError(code)
def whitespace_boundaries(words,clip):
    """Conservative physical gutters; no implicit wrap or semantic row merge."""
    selected=[w for w in words if clip.contains(fitz.Point((w[0]+w[2])/2,(w[1]+w[3])/2))]
    require(6<=len(selected)<=10000,"GUTTER_WORD_SCOPE_HOLD")
    require(all(clip.contains(fitz.Rect(w[:4])) for w in selected),"GUTTER_CLIP_CROSSES_WORD")
    def cuts(lo,hi,spans,gap):
        ordered=sorted(spans);right=ordered[0][1];edges=[lo]
        for left,end in ordered[1:]:
            if left-right>=gap:edges.append((right+left)/2)
            right=max(right,end)
        return edges+[hi]
    xs=cuts(clip.x0,clip.x1,[(w[0],w[2]) for w in selected],8)
    ys=cuts(clip.y0,clip.y1,[(w[1],w[3]) for w in selected],1.5)
    require(3<=len(xs)<=31 and 4<=len(ys)<=101,"GUTTER_GRID_SCOPE_HOLD")
    from bisect import bisect_right
    occupied=set()
    for w in selected:
        c=bisect_right(xs,(w[0]+w[2])/2)-1;r=bisect_right(ys,(w[1]+w[3])/2)-1
        require(0<=c<len(xs)-1 and 0<=r<len(ys)-1,"GUTTER_WORD_INDEX_HOLD")
        occupied.add((r,c))
    require(all(sum(rr==r for rr,c in occupied)>=2 for r in range(len(ys)-1)),"GUTTER_SPARSE_ROW_HOLD")
    require(all(sum(cc==c for r,cc in occupied)>=2 for c in range(len(xs)-1)),"GUTTER_SPARSE_COLUMN_HOLD")
    return xs,ys

def filled_rule_segments(page,clip=None):
    """Explicit filled-rule supplement, not a replacement of native geometry.
    Thin linear paths only; no raster inference, broad fill, or extrapolation."""
    segments=set()
    bounds=page.rect if clip is None else fitz.Rect(clip)
    for drawing in page.get_drawings():
        if drawing.get("type") not in ("f","fs") or drawing.get("fill") is None or drawing.get("fill_opacity",1)<=0:continue
        rects=[item[1] for item in drawing["items"] if item[0]=="re"]
        if not rects and drawing["items"] and all(item[0] in ("l","qu") for item in drawing["items"]):
            rects=[drawing["rect"]]
        for rect in rects:
            if not bounds.contains(rect):continue
            if 0<rect.width<=2 and rect.height>=5:
                x=(rect.x0+rect.x1)/2;a=(x,rect.y0);b=(x,rect.y1)
            elif 0<rect.height<=2 and rect.width>=5:
                y=(rect.y0+rect.y1)/2;a=(rect.x0,y);b=(rect.x1,y)
            else:continue
            segments.add((tuple(round(v,3) for v in a),tuple(round(v,3) for v in b)))
            require(len(segments)<=10000,"FILLED_RULE_SEGMENT_LIMIT")
    return sorted(segments)

def candidate(source,page_no,expected_sha,borderless_clip=None,gutter=False,filled_rules=False):
    require(not filled_rules or (borderless_clip is None and not gutter),"FILLED_RULE_MODE_HOLD")
    require(source.is_file() and not source.is_symlink() and source.stat().st_size<=80*1024*1024,"SOURCE_PATH_OR_SIZE_HOLD")
    require(re.fullmatch(r"[A-F0-9]{64}",expected_sha) is not None and sha(source)==expected_sha,"SOURCE_HASH_MISMATCH")
    with fitz.open(source) as doc:
        require(1<=page_no<=len(doc)<=10000,"PAGE_SCOPE_HOLD")
        page=doc[page_no-1]
        if borderless_clip is not None:
            require(len(borderless_clip)==4 and all(math.isfinite(v) for v in borderless_clip),"BORDERLESS_CLIP_HOLD")
            clip=fitz.Rect(borderless_clip)
            require(not clip.is_empty and page.rect.contains(clip) and page.rotation==0,"BORDERLESS_CLIP_HOLD")
            if gutter:
                from types import SimpleNamespace
                xs,ys=whitespace_boundaries(page.get_text("words"),clip)
                rects=[(xs[c],ys[r],xs[c+1],ys[r+1]) for r in range(len(ys)-1) for c in range(len(xs)-1)]
                tables=[SimpleNamespace(cells=rects,row_count=len(ys)-1,col_count=len(xs)-1,bbox=tuple(clip))]
            else:tables=page.find_tables(clip=clip,strategy="text",min_words_vertical=3,min_words_horizontal=2).tables
        elif filled_rules:
            require(page.rotation==0,"FILLED_RULE_ROTATION_HOLD")
            lines=filled_rule_segments(page)
            tables=page.find_tables(add_lines=lines,strategy="lines_strict").tables if lines else []
        else:tables=page.find_tables().tables
        words=page.get_text("words")
        require(len(words)<=50000 and len(tables)<=20,"NATIVE_GRID_LIMIT")
        lookup_budget=30000000
        results=[]
        for ix,t in enumerate(tables,1):
            rects=[tuple(c) for c in t.cells]
            require(0<len(rects)<=10000 and 1<=t.row_count<=10000 and 1<=t.col_count<=200 and t.row_count*t.col_count<=200000,"GRID_LIMIT")
            require(all(len(c)==4 and all(math.isfinite(v) for v in c) and c[0]<c[2] and c[1]<c[3] for c in rects),"GRID_RECT_HOLD")
            require(len(set(rects))==len(rects),"DUPLICATE_CELL")
            xs=sorted({c[i] for c in rects for i in (0,2)})
            ys=sorted({c[i] for c in rects for i in (1,3)})
            require(len(xs)==t.col_count+1 and len(ys)==t.row_count+1,"AMBIGUOUS_GRID_EDGES")
            xids={v:i for i,v in enumerate(xs)};yids={v:i for i,v in enumerate(ys)}
            cells=[];occupied=set();warnings=[];outside=[];assigned=0
            for c in rects:
                r,cl=yids[c[1]],xids[c[0]]
                rs,cs=yids[c[3]]-r,xids[c[2]]-cl
                for y in range(r,r+rs):
                    for x in range(cl,cl+cs):
                        require((y,x) not in occupied,"OVERLAPPING_CELL")
                        occupied.add((y,x))
                cells.append({"r":r,"c":cl,"rs":rs,"cs":cs,"bbox":list(c),"words":[]})
            # Prevent disproportionate geometry lookup work.
            lookup_budget-=len(words)*len(cells)
            require(lookup_budget>=0,"WORD_CELL_LOOKUP_LIMIT")
            table_bbox=fitz.Rect(t.bbox)
            if borderless_clip is not None:require(clip.contains(table_bbox),"BORDERLESS_TABLE_SCOPE_HOLD")
            # Reuse the same exact geometric predicates without rebuilding a
            # rectangle for every word/cell comparison.
            boxes=[fitz.Rect(c) for c in rects]
            for wi,w in enumerate(words):
                bbox=fitz.Rect(w[:4]);mid=(bbox.tl+bbox.br)*0.5
                if not table_bbox.contains(mid):outside.append(wi);continue
                hits=[i for i,box in enumerate(boxes) if box.contains(mid)]
                if len(hits)!=1:
                    warnings.append({"word_index":wi,"reason":"AMBIGUOUS_WORD_CELL","matches":len(hits)})
                    continue
                i=hits[0];contained=boxes[i].contains(bbox)
                cells[i]["words"].append({"source_word_index":wi,"text":w[4],"bbox":list(w[:4]),"block":w[5],"line":w[6],"word":w[7],"fully_contained":contained})
                assigned+=1
                if not contained:warnings.append({"word_index":wi,"reason":"WORD_BBOX_CROSSES_CELL"})
            results.append({"locator":f"pdf#page={page_no}/native-grid={ix}","bbox":list(t.bbox),"rows":t.row_count,"columns":t.col_count,"cells":cells,
              "native_words_total":len(words),"assigned_words":assigned,"outside_word_indices":outside,"warnings":warnings,
              "structure_state":"NATIVE_GEOMETRY_CANDIDATE_REVIEW_REQUIRED"})
        require(sha(source)==expected_sha,"SOURCE_CHANGED")
        result={"schema":"PI_NATIVE_GRID_CANDIDATE_V1","source_sha256":expected_sha,"physical_pages":len(doc),"physical_page":page_no,
          "coordinate_space":"PYMUPDF_PAGE_POINTS","engine_version":fitz.VersionBind,"tables":results,"numeric_admission":0,"production_admission":"DENIED","replacement_authorized":False}
        if borderless_clip is not None:
            result.update(schema="PI_NATIVE_BORDERLESS_GRID_CANDIDATE_V1",selected_clip=list(clip),strategy="WHITESPACE_GUTTERS_ONLY" if gutter else "TEXT_ALIGNMENT_ONLY",rule_absence="NOT_ESTABLISHED",semantic_binding="NOT_ESTABLISHED")
        if filled_rules:
            result["filled_rule_supplement"]={"strategy":"THIN_FILLED_VECTOR_LINES_STRICT","segment_count":len(lines),"independent_parser_match":"NOT_ASSESSED","replacement_authorized":False}
        return result
def trace_review(source, result):
    """Supplemental trace evidence for boundary-warning cells only.

    Preserve original candidate and raw draw-order glyphs. Never substitute
    text, infer spaces or certify visible rendering/semantic membership.
    """
    from collections import Counter
    import unicodedata
    require(sha(source)==result["source_sha256"],"TRACE_SOURCE_PIN_HOLD")
    with fitz.open(source) as doc:
        page=doc[result["physical_page"]-1]
        glyphs=[]
        for span in page.get_texttrace():
            if span["type"]!=0 or not math.isfinite(span.get("opacity",1)) or span.get("opacity",1)<=0:continue
            for pos,ch in enumerate(span["chars"]):
                box=tuple(ch[3])
                if not all(math.isfinite(v) for v in box) or box[0]>=box[2] or box[1]>=box[3]:continue
                glyphs.append({"text":chr(ch[0]),"bbox":list(box),"seqno":span["seqno"],"span_position":pos})
        require(len(glyphs)<=100000,"TRACE_GLYPH_LIMIT")
        records=[]
        budget=30000000
        for table in result["tables"]:
            cells=table["cells"]
            flagged={w["word_index"] for w in table["warnings"] if w["reason"]=="WORD_BBOX_CROSSES_CELL"}
            focus=[i for i,c in enumerate(cells) if any(w["source_word_index"] in flagged for w in c["words"])]
            require(len(focus)<=64,"TRACE_CELL_LIMIT")
            if not focus:continue
            budget-=len(glyphs)*len(focus)
            require(budget>=0,"TRACE_LOOKUP_LIMIT")
            assigned={i:[] for i in focus}
            ambiguous=0
            def inside(b,x,y):return b[0]<=x<b[2] and b[1]<=y<b[3]
            for g in glyphs:
                x=(g["bbox"][0]+g["bbox"][2])/2;y=(g["bbox"][1]+g["bbox"][3])/2
                selected=[i for i in focus if inside(cells[i]["bbox"],x,y)]
                if not selected:continue
                budget-=len(cells)
                require(budget>=0,"TRACE_LOOKUP_LIMIT")
                hits=[i for i,c in enumerate(cells) if inside(c["bbox"],x,y)]
                if len(hits)!=1:ambiguous+=1;continue
                assigned[hits[0]].append(g)
            for i in focus:
                c=cells[i];gs=assigned[i]
                b=c["bbox"]
                def inv(text):return Counter(ch for ch in unicodedata.normalize("NFC",text) if not ch.isspace())
                original=inv(" ".join(w["text"] for w in c["words"]))
                observed=inv("".join(g["text"] for g in gs))
                records.append({"table_locator":table["locator"],"row":c["r"]+1,"column":c["c"]+1,"bbox":b,
                    "source_word_indices":[w["source_word_index"] for w in c["words"]],
                    "trace_glyphs":gs,"trace_only_characters":dict(sorted((observed-original).items())),
                    "original_only_characters":dict(sorted((original-observed).items())),
                    "boundary_glyph_count":sum(not (b[0]<=g["bbox"][0] and b[1]<=g["bbox"][1] and g["bbox"][2]<=b[2] and g["bbox"][3]<=b[3]) for g in gs),
                    "ambiguous_glyphs_in_table_focus":ambiguous,"state":"SUPPLEMENTAL_TRACE_REVIEW_REQUIRED"})
    require(sha(source)==result["source_sha256"],"TRACE_SOURCE_CHANGED")
    return {"schema":"PI_NATIVE_GRID_TRACE_REVIEW_V1","source_sha256":result["source_sha256"],
            "physical_page":result["physical_page"],"engine_version":fitz.VersionBind,
            "records":records,"replacement_authorized":False,"numeric_admission":0,"production_admission":"DENIED"}

def main():
    p=argparse.ArgumentParser();p.add_argument("source",type=Path);p.add_argument("page",type=int);p.add_argument("sha");p.add_argument("out",type=Path);p.add_argument("--trace-review",type=Path);p.add_argument("--include-trace",action="store_true");p.add_argument("--borderless-clip",type=float,nargs=4);p.add_argument("--borderless-gutters",action="store_true");p.add_argument("--filled-rules",action="store_true");a=p.parse_args()
    require(a.borderless_clip is None or (a.trace_review is None and not a.include_trace),"BORDERLESS_TRACE_MODE_HOLD")
    require(not a.borderless_gutters or a.borderless_clip is not None,"GUTTER_CLIP_REQUIRED")
    require(not a.filled_rules or (not a.include_trace and a.trace_review is None and a.borderless_clip is None and not a.borderless_gutters),"FILLED_RULE_MODE_HOLD")
    result=candidate(a.source,a.page,a.sha,a.borderless_clip,a.borderless_gutters,a.filled_rules)
    require(not (a.include_trace and a.trace_review is not None),"TRACE_MODE_HOLD")
    if a.include_trace:result["trace_supplement"]=trace_review(a.source,result)
    require(str(a.out)=="-" or a.out.resolve()!=a.source.resolve(),"OUTPUT_SOURCE_PATH_HOLD")
    raw=json.dumps(result,ensure_ascii=False,separators=(",",":"),allow_nan=False).encode("utf8")
    if len(raw)>12*1024*1024:raise ValueError("NATIVE_GRID_OUTPUT_LIMIT")
    if a.trace_review is not None:
        require(a.trace_review.resolve()!=a.out.resolve() and a.trace_review.resolve()!=a.source.resolve(),"TRACE_OUTPUT_PATH_HOLD")
        supplement=json.dumps(trace_review(a.source,result),ensure_ascii=False,separators=(",",":"),allow_nan=False).encode("utf8")
        require(len(supplement)<=12*1024*1024,"TRACE_OUTPUT_LIMIT")
        with a.trace_review.open("xb") as stream:stream.write(supplement)
    if str(a.out)=="-":sys.stdout.buffer.write(raw)
    else:a.out.write_bytes(raw)
if __name__=="__main__":main()
