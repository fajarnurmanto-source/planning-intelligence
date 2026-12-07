"""Real APBD expenditure cross-page selected context benchmark.
Reuse existing engine invocations; measure outputs rather than implement PI extraction.
"""
import argparse, hashlib, json, re, time, traceback
from pathlib import Path
from importlib.util import spec_from_file_location,module_from_spec
spec=spec_from_file_location("extended",Path(__file__).with_name("pi-pdf-engine-extended.py"))
e=module_from_spec(spec);spec.loader.exec_module(e)
# Independently transcribed from physical pages 311/312, printed 258/259.
# Repeated account under distinct subactivities and zero amounts are intentional.
GOLD=[
("0002","00024","756741"),("0002","00025","9428497"),("0002","00026","4814762"),
("0003","00026","0"),("0003","00036","0"),
("0004","00026","225340"),("0004","00043","17890260"),("0004","00052","78854400"),
("0004","00080","3030000"),
("0005","00025","42477050"),("0005","00026","45900"),
("0007","00026","0"),("0007","00053","0"),
("0009","00026","98000"),("0009","00001","123640000"),("0009","00003","86350000"),
("0010","00026","0"),("0011","00024","253600")]
# Full account IDs; do not score suffix alone.
ACCOUNTS={x:"5.1.02.01.001."+x for x in ("00024","00025","00026","00036","00043","00052","00053")}
ACCOUNTS.update({"00080":"5.1.02.02.001.00080","00001":"5.1.02.04.001.00001","00003":"5.1.02.04.001.00003"})
GOLD=[("1.05.01.2.06."+sub,ACCOUNTS[acc],v) for sub,acc,v in GOLD]
def markdown_tables(text):
    # Output format normalization only. Preserve order of existing tables.
    blocks=[]
    for match in re.finditer(r"<table\b[\s\S]*?</table>|(?:^[ \t]*\|[^\n]*\n?)+",text,re.I|re.M):
        raw=match.group()
        if raw.lower().startswith("<table"):
            blocks.extend(e.m.html_tables(raw))
        else:
            rows=[]
            for line in raw.splitlines():
                if not line.strip().startswith("|"):continue
                cells=[x.strip() for x in line.strip().strip("|").split("|")]
                if all(re.fullmatch(r":?-{2,}:?",x) for x in cells):continue
                rows.append(cells)
            if rows:blocks.append(e.m.matrix(rows))
    return blocks
def score(tables):
    active=None; triples=[]; pairs=[]; headers=[]
    for table in tables:
        for row in table["rows"]:
            parts=[str(x or "") for x in row]
            combined=" ".join(parts)
            sub=re.search(r"1\.05\.01\.2\.06\.\d{4}",combined)
            if sub:
                active=sub.group();headers.append(active)
            if len(parts)<3:continue
            acc=e.clean(parts[0])
            if not re.fullmatch(r"5(?:\.\d+){5}",acc):continue
            amt=e.money(parts[2])
            if amt is None:continue
            pairs.append((acc,amt));triples.append((active,acc,amt))
    # Multiset comparisons prevent reuse of a single zero or repeated account row.
    from collections import Counter
    g=Counter(GOLD); p=Counter((a,v) for _,a,v in GOLD)
    hits=Counter(triples)&g; pair_hits=Counter(pairs)&p
    return {"expected":len(GOLD),"account_amount_matches":sum(pair_hits.values()),
            "subactivity_account_amount_matches":sum(hits.values()),
            "cross_page_expected":2,"cross_page_matches":sum(n for (s,a,v),n in hits.items() if s.endswith(".0005")),
            "observed_subactivities":list(dict.fromkeys(headers)),
            "details":[{"subactivity":s,"account":a,"amount":v,"match":bool(hits[(s,a,v)])} for s,a,v in GOLD],
            "observed_rows":triples,"table_shapes":[[len(t["rows"]),max(map(len,t["rows"]),default=0)] for t in tables]}
def main():
    p=argparse.ArgumentParser();p.add_argument("engine");p.add_argument("out",type=Path);a=p.parse_args()
    a.out.mkdir(parents=True,exist_ok=True);r={"engine":a.engine,"state":"NOT_RUN"}
    try:
        e.CASES["expenditure"]={"url":e.CASES["apbd"]["url"],"pages":[311,312]}
        r["source"]=e.obtain("expenditure",a.out)
        if r["source"]["sha256"]!="32C9CAD02B2AE49DCE72DBF851C59C2E97451410D1731303885F7BE835B064D9":raise ValueError("original source changed")
        conv=None
        if a.engine=="docling":
            from docling.document_converter import DocumentConverter,PdfFormatOption
            from docling.datamodel.base_models import InputFormat
            from docling.datamodel.pipeline_options import PdfPipelineOptions,TableFormerMode
            opt=PdfPipelineOptions(do_ocr=True,do_table_structure=True);opt.table_structure_options.mode=TableFormerMode.ACCURATE
            conv=DocumentConverter(format_options={InputFormat.PDF:PdfFormatOption(pipeline_options=opt)})
        start=time.monotonic()
        tables=e.process(a.engine,a.out/"sample.pdf",a.out,conv)
        r["seconds"]=round(time.monotonic()-start,2)
        r["table_output"]=score(tables)
        if a.engine in ("mineru","docling"):
            ordered=markdown_tables((a.out/"text.txt").read_text(encoding="utf8"))
            r["markdown_output"]=score(ordered)
        r["state"]="EXECUTED"
    except Exception as exc:
        traceback.print_exc();r.update(state="BLOCKED",error=type(exc).__name__+": "+str(exc)[:300])
    (a.out/"summary.json").write_text(json.dumps(r,ensure_ascii=False,indent=2),encoding="utf8")
    print("PI_EXPENDITURE="+json.dumps(r,ensure_ascii=False),flush=True)
if __name__=="__main__":main()
