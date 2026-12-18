"""Read-only fallback for a verified, already archived local PDF; no downloads."""
import sys,json,hashlib,pathlib
import fitz
p=pathlib.Path(sys.argv[1])
expected=sys.argv[2].lower()
def digest():
    with p.open('rb') as f:
        h=hashlib.sha256()
        for chunk in iter(lambda:f.read(1024*1024),b''):h.update(chunk)
        return h.hexdigest()
if not p.is_file() or p.is_symlink() or p.stat().st_size>64*1024*1024 or digest()!=expected:
    raise ValueError('ARCHIVE_PIN_HOLD')
with fitz.open(p) as doc:
    if not doc.is_pdf or doc.needs_pass or not 1<=len(doc)<=1500:
        raise ValueError('PDF_SCOPE_HOLD')
    pages=[]; size=0
    for page in doc:
        t=page.get_text()
        size+=len(t.encode('utf-8'))
        if len(t.encode('utf-8'))>200000 or size>8*1024*1024:
            raise ValueError('TEXT_SCOPE_HOLD')
        pages.append(t)
if digest()!=expected: raise ValueError('ARCHIVE_CHANGED_HOLD')
print(json.dumps({'sha256':expected,'pages':pages},ensure_ascii=True))
