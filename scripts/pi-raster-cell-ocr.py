"""Bounded alternate cell OCR view, never overwrites whole-page evidence."""
import cv2, numpy as np, hashlib, json, pathlib, sys, subprocess, time
p=pathlib.Path(sys.argv[1]);sha=sys.argv[2];grid=json.loads(sys.argv[3]);tess=sys.argv[4]
profile=sys.argv[5] if len(sys.argv)==6 else 'GRID_CLEANED_DEFAULT'
if len(sys.argv) not in (5,6) or profile not in ('GRID_CLEANED_DEFAULT','ORIGINAL_GRAYSCALE'):sys.exit(2)
original=profile=='ORIGINAL_GRAYSCALE'
if sha!=grid.get('raster_sha256' if original else 'ocr_input_raster_sha256'):sys.exit(2)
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
    margin=min(4 if original else 8,(x1-x0)//8,(y1-y0)//8)
    crop=im[y0+margin:y1-margin,x0+margin:x1-margin]
    # Remove residual border rules only along the outer crop strips.
    _,ink=cv2.threshold(crop,0,255,cv2.THRESH_BINARY_INV|cv2.THRESH_OTSU)
    ch0,cw0=ink.shape
    hh=cv2.morphologyEx(ink,cv2.MORPH_OPEN,cv2.getStructuringElement(cv2.MORPH_RECT,(max(8,int(cw0*.80)),1)))
    vv=cv2.morphologyEx(ink,cv2.MORPH_OPEN,cv2.getStructuringElement(cv2.MORPH_RECT,(1,max(8,int(ch0*.80)))))
    edge=np.zeros_like(ink);edge[:8,:]|=hh[:8,:];edge[-8:,:]|=hh[-8:,:]
    edge[:,:8]|=vv[:,:8];edge[:,-8:]|=vv[:,-8:]
    ink[edge!=0]=0
    if original:
        # Preserve antialiasing and faint glyphs in original raster. Only
        # observed outer strips are whitened; no character/value inference.
        crop=crop.copy();crop[edge!=0]=255
        scale=3 if min(ch0,cw0)<180 and crop.size*9<=2000000 else 2 if min(ch0,cw0)<180 and crop.size*4<=2000000 else 1
    else:
        crop=255-ink
        scale=2 if min(ch0,cw0)<180 and crop.size*4<=2000000 else 1
    if scale>1:crop=cv2.resize(crop,None,fx=scale,fy=scale,interpolation=cv2.INTER_CUBIC)
    crop=cv2.copyMakeBorder(crop,12,12,12,12,cv2.BORDER_CONSTANT,value=255)
    # One-line recognition for narrow cells with only one occupied horizontal band;
    # no numeric whitelist or expected value used.
    ys_ink=np.flatnonzero(np.any(ink!=0,axis=1))
    bands=np.split(ys_ink,np.flatnonzero(np.diff(ys_ink)>5)+1) if len(ys_ink) else []
    mode='7' if len(bands)==1 else '6'
    ok,enc=cv2.imencode('.png',crop)
    if not ok:sys.exit(2)
    blob=enc.tobytes();ch,cw=crop.shape
    q=dict(**z,box=[x0,y0,x1,y1],crop_sha256=hashlib.sha256(blob).hexdigest().upper(),
           crop_width=cw,crop_height=ch,origin=[x0+margin,y0+margin],scale=scale,padding=12,psm=mode)
    if time.monotonic()>=deadline:
        q.update(state='BUDGET_HOLD');out.append(q);continue
    try:
        r=subprocess.run([tess,'stdin','stdout','-l','ind+eng','--psm',mode,'tsv'],input=blob,
                         stdout=subprocess.PIPE,stderr=subprocess.PIPE,timeout=min(8,max(1,deadline-time.monotonic())))
        if r.returncode or len(r.stdout)>65536:q.update(state='OCR_EXECUTION_HOLD')
        else:q.update(state='TSV_CANDIDATE',tsv=r.stdout.decode('utf-8',errors='strict'))
    except (subprocess.TimeoutExpired,UnicodeError):q.update(state='OCR_EXECUTION_HOLD')
    out.append(q)
result=dict(schema='PI_CELL_OCR_VIEW_V1',input_sha256=sha,cells=out)
if original:result['profile']=profile
print(json.dumps(result,ensure_ascii=False,separators=(',',':')))
