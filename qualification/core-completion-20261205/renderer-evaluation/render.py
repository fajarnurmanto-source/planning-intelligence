import argparse,hashlib,json,time
from pathlib import Path
import pypdfium2 as pdfium
import cv2
root=Path(__file__).resolve().parent
args=argparse.ArgumentParser()
args.add_argument('--source',type=Path,required=True)
source=args.parse_args().source
expected='BA65A1F5700187720A7F0712C1AD072168ED61DD81FA42B091410416C124C3CF'
assert hashlib.sha256(source.read_bytes()).hexdigest().upper()==expected
start=time.monotonic()
with pdfium.PdfDocument(source) as doc:
    assert len(doc)==148
    page=doc[82]
    width,height=page.get_size()
    bitmap=page.render(scale=3200/max(width,height))
    arr=bitmap.to_numpy()
    assert arr.shape[0]<=3201 and arr.shape[1]<=3201
    assert cv2.imwrite(str(root/'page83.png'),arr)
    shape=list(arr.shape)
    bitmap.close()
    page.close()
receipt={'schema':'PI_PDFIUM_RENDER_EVALUATION_V1','scope':'PINNED_ORIGINAL_P83_ONLY_QA_NOT_RUNTIME_ENGINE','source_sha256':expected,'page':83,'pages':148,'pypdfium2':str(pdfium.PYPDFIUM_INFO),'pdfium':str(pdfium.PDFIUM_INFO),'shape':shape,'raster_sha256':hashlib.sha256((root/'page83.png').read_bytes()).hexdigest().upper(),'render_ms':round((time.monotonic()-start)*1000,2),'source_preserved':hashlib.sha256(source.read_bytes()).hexdigest().upper()==expected,'production_mutation':'NONE','security_clearance':'NOT_ASSESSED','numeric_admission':0,'production_admission':'DENIED'}
(root/'render-receipt.json').write_text(json.dumps(receipt,indent=2),encoding='utf-8')
print(json.dumps(receipt))
