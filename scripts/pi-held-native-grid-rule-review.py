"""Independent PDF line geometry review. QA only, no replacement or numeric admission."""
import argparse, hashlib, json, math
from pathlib import Path
import pdfplumber

PIN = "836241DC4E412AC0798ECA3F9471F1B54A0A7A8F7B85CD7F4ACDEF9B30F895DD"
def check(ok, code):
    if not ok: raise RuntimeError(code)
def sha(p):
    with p.open("rb") as f: return hashlib.file_digest(f,"sha256").hexdigest().upper()
def coverage(rules, pos, start, end, tolerance=1.0):
    intervals = sorted((max(start,a),min(end,b)) for x,a,b in rules if abs(x-pos)<=tolerance and b>start and a<end)
    total=0.; cursor=start
    for a,b in intervals:
        if b>cursor:
            total+=b-max(a,cursor);cursor=b
    return total/(end-start)
def rectangle_matches(candidate, independent, tolerance=1.0):
    """Reciprocal unique coordinate agreement; ambiguous matches stay held."""
    check(len(candidate)*len(independent)<=5000000,"RECTANGLE_LOOKUP_LIMIT")
    forward=[[] for _ in candidate];reverse=[[] for _ in independent]
    for i,a in enumerate(candidate):
        for j,b in enumerate(independent):
            if all(abs(x-y)<=tolerance for x,y in zip(a,b)):
                forward[i].append(j);reverse[j].append(i)
    return [("UNIQUE_RECIPROCAL_RECTANGLE_MATCH" if len(h)==1 and len(reverse[h[0]])==1
             else "NO_RECTANGLE_MATCH" if not h else "AMBIGUOUS_RECTANGLE_MATCH") for h in forward]

def self_test():
    a=[(0,0,10,10),(10,0,20,10),(30,0,40,10)]
    b=[(.1,.1,10.1,10.1),(10,0,20,10),(10.1,0,20.1,10)]
    check(rectangle_matches(a,b)==["UNIQUE_RECIPROCAL_RECTANGLE_MATCH","AMBIGUOUS_RECTANGLE_MATCH","NO_RECTANGLE_MATCH"],"RECTANGLE_NEGATIVE_CONTROL")
    check(rectangle_matches([a[0],a[0]], [b[0]])==["AMBIGUOUS_RECTANGLE_MATCH"]*2,"RECIPROCAL_NEGATIVE_CONTROL")

def main():
    self_test()
    p=argparse.ArgumentParser();p.add_argument("source",type=Path);p.add_argument("candidate",type=Path);p.add_argument("out",type=Path);a=p.parse_args()
    check(a.source.is_file() and sha(a.source)==PIN,"SOURCE_PIN")
    check(a.candidate.stat().st_size<=12*1024*1024,"CANDIDATE_LIMIT")
    c=json.loads(a.candidate.read_text(encoding="utf8"))
    check(c["source_sha256"]==PIN and c["physical_page"]==112 and c["physical_pages"]==124
          and c["engine_version"]=="1.26.7" and not c["replacement_authorized"] and len(c["tables"])==1,"CANDIDATE_SCOPE")
    t=c["tables"][0];check((t["rows"],t["columns"],len(t["cells"]))==(22,50,1041),"KNOWN_CANDIDATE")
    with pdfplumber.open(a.source) as doc:
        check(len(doc.pages)==124,"PAGE_COUNT")
        page=doc.pages[111];edges=page.edges
        check(len(edges)<=100000,"EDGE_LIMIT")
        # Native PDF rules from pdfminer/pdfplumber, not fitz table inference.
        horizontal=[];vertical=[]
        for e in edges:
            if e["orientation"]=="h" and e["x1"]>e["x0"]:
                horizontal.append((float(e["top"]),float(e["x0"]),float(e["x1"])))
            elif e["orientation"]=="v" and e["bottom"]>e["top"]:
                vertical.append((float(e["x0"]),float(e["top"]),float(e["bottom"])))
        check(horizontal and vertical,"NO_INDEPENDENT_RULES")
        check(all(math.isfinite(v) for r in horizontal+vertical for v in r),"RULE_FINITE")
        rows=[]
        for cell in t["cells"]:
            x0,y0,x1,y1=cell["bbox"]
            ratios=[coverage(horizontal,y0,x0,x1),coverage(horizontal,y1,x0,x1),
                    coverage(vertical,x0,y0,y1),coverage(vertical,x1,y0,y1)]
            rows.append({"row":cell["r"]+1,"column":cell["c"]+1,"rowspan":cell["rs"],"colspan":cell["cs"],
                         "boundary_coverage":[round(x,5) for x in ratios],
                         "state":"BOUNDARIES_SUPPORTED" if min(ratios)>=.90 else "BOUNDARY_REVIEW_REQUIRED"})
        # Compare independent table shapes and cell rectangles; tolerance is
        # explicit and never authorizes an interpretation of text or values.
        tables=page.find_tables()
        independent=[]
        for it in tables:
            rects=it.cells
            independent.append({"bbox":list(it.bbox),"rows":len(it.rows),
                "columns":len(it.columns),"cells":len(rects)})
        rects=[tuple(r) for it in tables for r in it.cells]
        check(len(rects)<=10000 and all(len(r)==4 and all(math.isfinite(v) for v in r) and r[0]<r[2] and r[1]<r[3] for r in rects),"INDEPENDENT_RECTANGLE_HOLD")
        matches=rectangle_matches([tuple(c["bbox"]) for c in t["cells"]],rects)
        counts={}
        for row,cell,match in zip(rows,t["cells"],matches):
            row["independent_rectangle_state"]=match
            row["native_word_count"]=len(cell["words"])
            row["all_native_words_contained"]=all(w["fully_contained"] for w in cell["words"])
            row["candidate_bbox"]=cell["bbox"]
            # Even strong geometry is NOT semantic or replacement admission.
            row["geometry_state"]=("DUAL_GEOMETRY_SUPPORTED" if match=="UNIQUE_RECIPROCAL_RECTANGLE_MATCH" and row["state"]=="BOUNDARIES_SUPPORTED" else "GEOMETRY_REVIEW_REQUIRED")
            key=row["geometry_state"]+("_TEXT_BEARING" if row["native_word_count"] else "_NO_NATIVE_WORDS")
            counts[key]=counts.get(key,0)+1
        # Independently assign native words by cell-centre, retaining boundary
        # crossers and unassigned words as review items. No numeric conversion.
        native=page.extract_words(x_tolerance=1,y_tolerance=1)
        check(len(native)<=50000 and len(native)*len(rows)<=30000000,"INDEPENDENT_WORD_LOOKUP_LIMIT")
        focus=list(enumerate(rows))
        word_assignments=[0]*len(native)
        review=[]
        import unicodedata
        def normalized(words):
            return " ".join(unicodedata.normalize("NFC"," ".join(words)).split())
        for i,row in focus:
            cell=t["cells"][i]
            x0,y0,x1,y1=cell["bbox"]
            hit=[]
            for wi,w in enumerate(native):
                wx0,wy0,wx1,wy1=map(float,(w["x0"],w["top"],w["x1"],w["bottom"]))
                if x0<=(wx0+wx1)/2<x1 and y0<=(wy0+wy1)/2<y1:
                    hit.append(w)
                    word_assignments[wi]+=1
            hit.sort(key=lambda w:(round(float(w["top"]),1),float(w["x0"])))
            left=normalized([w["text"] for w in sorted(cell["words"],key=lambda w:(round(w["bbox"][1],1),w["bbox"][0]))])
            right=normalized([w["text"] for w in hit])
            state=("BOTH_NO_NATIVE_WORDS" if not left and not right else
                   "EXACT_NORMALIZED_NATIVE_TEXT_MATCH" if left==right else "NATIVE_TEXT_REVIEW_REQUIRED")
            review.append({"geometry_state":row["geometry_state"],"row":row["row"],"column":row["column"],"bbox":cell["bbox"],
                           "state":state,"pymupdf_word_count":len(cell["words"]),"pdfplumber_word_count":len(hit),
                           "pymupdf_literal":left,"pdfplumber_literal":right,
                           "independent_words_contained":all(float(w["x0"])>=x0 and float(w["x1"])<=x1 and float(w["top"])>=y0 and float(w["bottom"])<=y1 for w in hit)})
        # Preserve prior held-subset receipt while extending coverage to all
        # candidate cells. No inferred words or semantic promotion.
        all_review=review
        review=[x for x in all_review if x["geometry_state"]=="GEOMETRY_REVIEW_REQUIRED"]
        check(len(all_review)==len(rows) and len(review)==101,"FULL_TEXT_SCOPE_HOLD")
        full_counts={}
        for item in all_review:
            left="".join(item["pymupdf_literal"].split())
            right="".join(item["pdfplumber_literal"].split())
            key=item["state"]
            if key=="NATIVE_TEXT_REVIEW_REQUIRED" and left==right:
                key="WHITESPACE_SEGMENTATION_ONLY"
            full_counts[key]=full_counts.get(key,0)+1
        tx0,ty0,tx1,ty1=t["bbox"]
        inside=[]
        for wi,w in enumerate(native):
            mx=(float(w["x0"])+float(w["x1"]))/2
            my=(float(w["top"])+float(w["bottom"]))/2
            if tx0<=mx<tx1 and ty0<=my<ty1:
                inside.append(wi)
        inside_set=set(inside)
        assignment_audit={
            "native_words_on_page":len(native),"word_centres_inside_table":len(inside),
            "uniquely_assigned_inside":sum(word_assignments[i]==1 for i in inside),
            "unassigned_inside":sum(word_assignments[i]==0 for i in inside),
            "multiply_assigned_inside":sum(word_assignments[i]>1 for i in inside),
            "assigned_outside_table":sum(n>0 for i,n in enumerate(word_assignments) if i not in inside_set)}
        text_counts={}
        for item in review:
            key=item["state"];text_counts[key]=text_counts.get(key,0)+1
        # Diagnostic classifications only: never replace literal evidence.
        # Compare character inventories separately from reading order and
        # whitespace to isolate segmentation versus substantive differences.
        from collections import Counter
        mismatch_details=[]
        for item in review:
            if item["state"]!="NATIVE_TEXT_REVIEW_REQUIRED":continue
            atext=item["pymupdf_literal"];btext=item["pdfplumber_literal"]
            ac="".join(atext.split());bc="".join(btext.split())
            if ac==bc:
                reason="WHITESPACE_SEGMENTATION_ONLY"
            elif Counter(ac)==Counter(bc):
                reason="CHARACTER_ORDER_REVIEW_REQUIRED"
            else:
                reason="CHARACTER_CONTENT_REVIEW_REQUIRED"
            mismatch_details.append({**item,"diagnostic_reason":reason,
                "pymupdf_only_characters":dict(sorted((Counter(ac)-Counter(bc)).items())),
                "pdfplumber_only_characters":dict(sorted((Counter(bc)-Counter(ac)).items()))})
        check(len(mismatch_details)<=101,"TEXT_MISMATCH_SCOPE_HOLD")
        residual=[]
        for item in all_review:
            left="".join(item["pymupdf_literal"].split())
            right="".join(item["pdfplumber_literal"].split())
            if left==right:continue
            residual.append({**item,
                "diagnostic_reason":"CHARACTER_ORDER_REVIEW_REQUIRED" if Counter(left)==Counter(right) else "CHARACTER_CONTENT_REVIEW_REQUIRED",
                "pymupdf_only_characters":dict(sorted((Counter(left)-Counter(right)).items())),
                "pdfplumber_only_characters":dict(sorted((Counter(right)-Counter(left)).items()))})
        check(len(residual)==full_counts.get("NATIVE_TEXT_REVIEW_REQUIRED",0),"FULL_RESIDUAL_COUNT_HOLD")
        # Bound console disclosure; full evidence remains in the QA artifact.
        unmatched=[{"row":row["row"],"column":row["column"],"bbox":cell["bbox"],
                    "rowspan":cell["rs"],"colspan":cell["cs"],"native_word_count":len(cell["words"]),
                    "state":match} for row,cell,match in zip(rows,t["cells"],matches)
                    if match!="UNIQUE_RECIPROCAL_RECTANGLE_MATCH"]
        check(len(unmatched)==len(rows)-matches.count("UNIQUE_RECIPROCAL_RECTANGLE_MATCH"),"RECTANGLE_RESIDUAL_COUNT_HOLD")
        # Inspect native glyphs, not a larger guessed word crop. This can
        # expose characters excluded by word-centre assignment without
        # asserting that adjacent cells belong to the same semantic field.
        import fitz
        glyph_audit=[]
        with fitz.open(a.source) as fd:
            fp=fd[111]
            raw=fp.get_text("rawdict")
            glyphs=[ch for block in raw["blocks"] if block.get("type")==0
                    for line in block["lines"] for span in line["spans"] for ch in span["chars"]]
            independent_chars=page.chars
            # Trace exposes native PDF text drawing operations, independent of
            # structured text filtering. Preserve visibility and sequence metadata.
            trace=[]
            for span in fp.get_texttrace():
                for ch in span["chars"]:
                    trace.append({"text":chr(ch[0]),"bbox":ch[3],"type":span["type"],
                                  "opacity":span.get("opacity",1),"seqno":span["seqno"]})
            check(len(trace)<=100000,"TRACE_SCOPE_HOLD")
            check(len(glyphs)<=100000 and len(independent_chars)<=100000 and len(residual)<=16,"GLYPH_SCOPE_HOLD")
            for item in residual:
                x0,y0,x1,y1=item["bbox"]
                def select(chars,coords,letter):
                    result=[]
                    for ch in chars:
                        a0,b0,a1,b1=coords(ch)
                        if a1<=x0 or a0>=x1 or b1<=y0 or b0>=y1:continue
                        center=x0<=(a0+a1)/2<x1 and y0<=(b0+b1)/2<y1
                        contained=x0<=a0 and a1<=x1 and y0<=b0 and b1<=y1
                        result.append({"text":ch[letter],"bbox":[a0,b0,a1,b1],
                                       "centre_inside":center,"fully_contained":contained})
                    return result
                left=select(glyphs,lambda ch:ch["bbox"],"c")
                right=select(independent_chars,lambda ch:(ch["x0"],ch["top"],ch["x1"],ch["bottom"]),"text")
                def inventory(chars,mode):
                    return Counter(c for ch in chars if ch[mode]
                                   for c in unicodedata.normalize("NFC",ch["text"]) if not c.isspace())
                la=inventory(left,"centre_inside");ra=inventory(right,"centre_inside")
                visible_trace=[ch for ch in trace if ch["type"]==0 and ch["opacity"]>0]
                traced=select(visible_trace,lambda ch:ch["bbox"],"text")
                ta=inventory(traced,"centre_inside")
                # Preserve order independently of inventory agreement. Never
                # synthesize spaces, punctuation or text from adjacent cells.
                trace_boundary=[ch for ch in traced if ch["centre_inside"] and not ch["fully_contained"]]
                trace_boundary.sort(key=lambda ch:(round(ch["bbox"][1],1),ch["bbox"][0]))
                trace_observation={"visible_fill_glyphs_intersecting":len(traced),
                    "centre_inventory_matches_independent":ta==ra,
                    "trace_only_centre_characters":dict(sorted((ta-ra).items())),
                    "independent_only_centre_characters":dict(sorted((ra-ta).items())),
                    "boundary_glyphs":trace_boundary,
                    "boundary_sequence":"".join(ch["text"] for ch in trace_boundary),
                    "state":"TRACE_CANDIDATE_ONLY_REVIEW_REQUIRED"}
                glyph_audit.append({"row":item["row"],"column":item["column"],"bbox":item["bbox"],
                    "pymupdf_intersecting_glyphs":len(left),"pdfplumber_intersecting_glyphs":len(right),
                    "pymupdf_centre_inventory":dict(sorted(la.items())),
                    "pdfplumber_centre_inventory":dict(sorted(ra.items())),
                    "centre_inventory_match":la==ra,
                    "native_visible_fill_trace":trace_observation,
                    "pymupdf_only_centre_characters":dict(sorted((la-ra).items())),
                    "pdfplumber_only_centre_characters":dict(sorted((ra-la).items())),
                    "pymupdf_boundary_glyphs":[ch for ch in left if not ch["fully_contained"]],
                    "pdfplumber_boundary_glyphs":[ch for ch in right if not ch["fully_contained"]],
                    "state":"GLYPH_DIAGNOSTIC_ONLY_REVIEW_REQUIRED"})
        # Test whether the sole unmatched spanning cell is a separate
        # banner immediately above the independent table, not lost body cells.
        # This is geometry evidence only, not automatic header semantics.
        span_review=[]
        for item in unmatched:
            x0,y0,x1,y1=item["bbox"]
            candidates=[]
            for it in independent:
                a0,b0,a1,b1=it["bbox"]
                if abs(x0-a0)<=1 and abs(x1-a1)<=1 and abs(y1-b0)<=1 and y0<b0 and y1<b1:
                    candidates.append(it)
            span_review.append({**item,"adjacent_independent_table_matches":len(candidates),
                "state":"ADJACENT_FULL_WIDTH_BANNER_CANDIDATE" if len(candidates)==1 and item["colspan"]==t["columns"] and item["rowspan"]==1 else "STRUCTURAL_REVIEW_REQUIRED",
                "semantic_role":"NOT_ESTABLISHED"})
        supported=sum(r["state"]=="BOUNDARIES_SUPPORTED" for r in rows)
        out={"schema":"PI_HELD_NATIVE_GRID_INDEPENDENT_RULE_REVIEW_V1","source_sha256":PIN,
            "page":112,"candidate_sha256":sha(a.candidate),"engine":"pdfplumber "+pdfplumber.__version__,
            "horizontal_rules":len(horizontal),"vertical_rules":len(vertical),
            "candidate_cells":len(rows),"four_boundaries_supported":supported,
            "boundary_review_required":len(rows)-supported,"independent_tables":independent,
            "candidate_boundary_warning_count":len(t["warnings"]),
            "reciprocal_rectangle_counts":{k:matches.count(k) for k in sorted(set(matches))},
            "geometry_text_bearing_counts":counts,
            "rectangle_negative_controls":"PASS",
            "full_candidate_native_text_comparison_counts":full_counts,
            "independent_word_assignment_audit":assignment_audit,
            "full_candidate_native_text_review":all_review,
            "geometry_hold_native_text_comparison_counts":text_counts,
            "geometry_hold_native_text_review":review,
            "native_text_mismatch_diagnostics":mismatch_details,
            "full_candidate_text_residuals":residual,
            "unmatched_candidate_rectangles":unmatched,
            "spanning_rectangle_review":span_review,
            "candidate_word_boundary_warnings":t["warnings"],
            "residual_native_glyph_audit":glyph_audit,
            "threshold":{"coordinate_tolerance_points":1.0,"minimum_boundary_coverage":0.90},
            "state":"INDEPENDENT_RULE_COMPARISON_COMPLETE_REVIEW_REQUIRED",
            "limits":"Vector-rule agreement does not prove merged-cell identity, text assignment, header semantics or numeric accuracy.",
            "replacement_authorized":False,"numeric_admission":0,"production_admission":"DENIED","cells":rows}
    check(sha(a.source)==PIN,"SOURCE_CHANGED")
    with a.out.open("x",encoding="utf8") as f:json.dump(out,f,ensure_ascii=False,indent=2)
    print("PI_HELD_GRID_RULE_REVIEW="+json.dumps({k:(v[:16] if k in ("full_candidate_text_residuals","unmatched_candidate_rectangles","candidate_word_boundary_warnings") else v) for k,v in out.items() if k not in ("cells","geometry_hold_native_text_review","full_candidate_native_text_review")}),flush=True)
if __name__=="__main__":main()
