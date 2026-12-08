"""Bounded native PDF geometry candidate; no inference, OCR, or semantic admission.
Original PDF bytes and original physical-page locator are mandatory."""
import argparse,hashlib,json,math,re,sys
from pathlib import Path
import fitz
def sha(p):
    with p.open("rb") as f:return hashlib.file_digest(f,"sha256").hexdigest().upper()
def require(condition,code):
    if not condition:raise ValueError(code)
def candidate(source,page_no,expected_sha):
    require(source.is_file() and not source.is_symlink() and source.stat().st_size<=80*1024*1024,"SOURCE_PATH_OR_SIZE_HOLD")
    require(re.fullmatch(r"[A-F0-9]{64}",expected_sha) is not None and sha(source)==expected_sha,"SOURCE_HASH_MISMATCH")
    with fitz.open(source) as doc:
        require(1<=page_no<=len(doc)<=10000,"PAGE_SCOPE_HOLD")
        page=doc[page_no-1]
        tables=page.find_tables().tables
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
        return {"schema":"PI_NATIVE_GRID_CANDIDATE_V1","source_sha256":expected_sha,"physical_pages":len(doc),"physical_page":page_no,
          "coordinate_space":"PYMUPDF_PAGE_POINTS","engine_version":fitz.VersionBind,"tables":results,"numeric_admission":0,"production_admission":"DENIED","replacement_authorized":False}
def main():
    p=argparse.ArgumentParser();p.add_argument("source",type=Path);p.add_argument("page",type=int);p.add_argument("sha");p.add_argument("out",type=Path);a=p.parse_args()
    result=candidate(a.source,a.page,a.sha)
    raw=json.dumps(result,ensure_ascii=False,separators=(",",":"),allow_nan=False).encode("utf8")
    if len(raw)>12*1024*1024:raise ValueError("NATIVE_GRID_OUTPUT_LIMIT")
    if str(a.out)=="-":sys.stdout.buffer.write(raw)
    else:a.out.write_bytes(raw)
if __name__=="__main__":main()
