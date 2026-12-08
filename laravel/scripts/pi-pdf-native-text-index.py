"""Native-first lexical evidence for the existing PI PDF job.
Read original once, emit one JSONL row per physical page. No OCR or structure admission."""
import argparse, hashlib, json, re
from pathlib import Path
import fitz
MAX_BYTES=128*1024*1024
MAX_ROW=4*1024*1024
def require(ok,code):
    if not ok:raise ValueError(code)
def digest(path):
    with path.open("rb") as f:return hashlib.file_digest(f,"sha256").hexdigest().upper()
def index(source,pin,physical,out):
    require(source.is_file() and not source.is_symlink() and source.stat().st_size<=80*1024*1024,"SOURCE_SCOPE")
    require(re.fullmatch(r"[A-F0-9]{64}",pin) and digest(source)==pin,"SOURCE_PIN")
    require(1<=physical<=10000,"PAGE_LIMIT")
    used=0;nonempty=0
    with fitz.open(source) as doc, out.open("wb") as target:
        require(len(doc)==physical and not doc.needs_pass,"PAGE_SCOPE")
        def emit(row):
            nonlocal used
            raw=(json.dumps(row,ensure_ascii=False,separators=(",",":"),allow_nan=False)+"\n").encode("utf8")
            require(len(raw)<=MAX_ROW and used+len(raw)<=MAX_BYTES,"NATIVE_TEXT_INDEX_LIMIT")
            target.write(raw);used+=len(raw)
        emit({"schema":"PI_NATIVE_TEXT_INDEX_V1","source_sha256":pin,"physical_pages":physical,
              "engine":"pymupdf","engine_version":fitz.VersionBind,"scope":"NATIVE_TEXT_ONLY",
              "numeric_admission":0,"production_admission":"DENIED"})
        for i in range(physical):
            page=doc[i]
            text=page.get_text()
            nonempty+=bool(text.strip())
            emit({"page":i+1,"locator":f"pdf#page={i+1}","text":text,
                  "text_sha256":hashlib.sha256(text.encode("utf8")).hexdigest().upper(),
                  "state":"NATIVE_TEXT_CANDIDATE" if text.strip() else "NO_NATIVE_TEXT_OBSERVED"})
            del page,text
        require(digest(source)==pin,"SOURCE_CHANGED")
        emit({"schema":"PI_NATIVE_TEXT_INDEX_END_V1","pages":physical,"nonempty_pages":nonempty})
def main():
    p=argparse.ArgumentParser();p.add_argument("source",type=Path);p.add_argument("sha");p.add_argument("pages",type=int);p.add_argument("out",type=Path)
    a=p.parse_args();index(a.source,a.sha,a.pages,a.out)
if __name__=="__main__":main()
