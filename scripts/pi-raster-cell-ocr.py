"""Bounded alternate cell OCR view, never overwrites whole-page evidence."""
import cv2, numpy as np, hashlib, json, pathlib, sys, subprocess, time
p=pathlib.Path(sys.argv[1]);sha=sys.argv[2];grid=json.loads(sys.argv[3]);tess=sys.argv[4]
data=p.read_bytes()
if len(data)>32*1024*1024 or hashlib.sha256(data).hexdigest().upper()!=sha:sys.exit(2)
im=cv2.imdecode(np.frombuffer(data,np.uint8),cv2.IMREAD_GRAYSCALE)
if im is None:sys.exit(2)
h,w=im.shape
if h*w>20000000 or (w,h)!=(grid['width'],grid['height']):sys.exit(2)
xs,ys=grid['x_edges'],grid['y_edges'];rects=grid['cell_rectangles']
if len(rects)>120:sys.exit(2)
out=[];deadline=time.monotonic()+100
for z in rects:
    x0,x1=xs[z['column']-1],xs[z['column_end']]
    y0,y1=ys[z['row']-1],ys[z['row_end']]
    if not(0<=x0<x1<w and 0<=y0<y1<h):sys.exit(2)
    margin=min(3,(x1-x0)//5,(y1-y0)//5)
    crop=im[y0+margin:y1-margin,x0+margin:x1-margin]
    # Keep source-aligned crop; pad only, no inferred text or resizing.
    crop=cv2.copyMakeBorder(crop,12,12,12,12,cv2.BORDER_CONSTANT,value=255)
    ok,enc=cv2.imencode('.png',crop)
    if not ok:sys.exit(2)
    blob=enc.tobytes();ch,cw=crop.shape
    q=dict(**z,box=[x0,y0,x1,y1],crop_sha256=hashlib.sha256(blob).hexdigest().upper(),
           crop_width=cw,crop_height=ch,origin=[x0+margin-12,y0+margin-12])
    if time.monotonic()>=deadline:
        q.update(state='BUDGET_HOLD');out.append(q);continue
    try:
        r=subprocess.run([tess,'stdin','stdout','-l','ind+eng','--psm','6','tsv'],input=blob,
                         stdout=subprocess.PIPE,stderr=subprocess.PIPE,timeout=min(8,max(1,deadline-time.monotonic())))
        if r.returncode or len(r.stdout)>65536:q.update(state='OCR_EXECUTION_HOLD')
        else:q.update(state='TSV_CANDIDATE',tsv=r.stdout.decode('utf-8',errors='strict'))
    except (subprocess.TimeoutExpired,UnicodeError):q.update(state='OCR_EXECUTION_HOLD')
    out.append(q)
print(json.dumps(dict(schema='PI_CELL_OCR_VIEW_V1',input_sha256=sha,cells=out),ensure_ascii=False,separators=(',',':')))
