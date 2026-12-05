"""Bounded OpenCV adapter for one closed rectangular grid. No OCR or value inference."""
import hashlib,json,pathlib,sys
import cv2
import numpy as np
p=pathlib.Path(sys.argv[1]); expected=sys.argv[2]; dest=pathlib.Path(sys.argv[3])
def emit(state,**kw):
    print(json.dumps(dict(state=state,**kw),separators=(",",":")));sys.exit(0)
if not p.is_file() or p.is_symlink() or p.stat().st_size>32*1024*1024:
    emit("GRID_RASTER_SCOPE_HOLD")
data=p.read_bytes()
sha=hashlib.sha256(data).hexdigest().upper()
if sha!=expected:emit("GRID_RASTER_PIN_HOLD")
gray=cv2.imdecode(np.frombuffer(data,dtype=np.uint8),cv2.IMREAD_GRAYSCALE)
if gray is None:emit("GRID_DECODE_HOLD")
h,w=gray.shape
if min(h,w)<100 or max(h,w)>8000 or h*w>20000000:emit("GRID_RASTER_SCOPE_HOLD")
_,bw=cv2.threshold(gray,0,255,cv2.THRESH_BINARY_INV|cv2.THRESH_OTSU)
horizontal=cv2.morphologyEx(bw,cv2.MORPH_OPEN,cv2.getStructuringElement(cv2.MORPH_RECT,(max(25,w//30),1)))
vertical=cv2.morphologyEx(bw,cv2.MORPH_OPEN,cv2.getStructuringElement(cv2.MORPH_RECT,(1,max(25,h//30))))
combined=cv2.bitwise_or(horizontal,vertical)
n,labels,stats,_=cv2.connectedComponentsWithStats(combined,connectivity=8)
if n>10000:emit("GRID_COMPONENT_LIMIT_HOLD")
def edges(mask):
    hits=np.flatnonzero(mask)
    if len(hits)==0:return []
    groups=np.split(hits,np.flatnonzero(np.diff(hits)>1)+1)
    return [int((g[0]+g[-1])//2) for g in groups]
candidates=[]
for x,y,ww,hh,area in stats[1:]:
    x,y,ww,hh,area=map(int,(x,y,ww,hh,area))
    if ww<100 or hh<100 or area<500:continue
    a=horizontal[y:y+hh,x:x+ww];b=vertical[y:y+hh,x:x+ww]
    ys=[y+i for i in edges(np.count_nonzero(a,axis=1)>=0.90*ww)]
    xs=[x+i for i in edges(np.count_nonzero(b,axis=0)>=0.90*hh)]
    if len(xs)<3 or len(ys)<3 or len(xs)>101 or len(ys)>101:continue
    if min(np.diff(xs))<12 or min(np.diff(ys))<12 or (len(xs)-1)*(len(ys)-1)>1000:continue
    # All detected edges must span the outer frame; reject partial internal rules
    # rather than misreading merged cells as a regular grid.
    if max(xs[0]-x,x+ww-1-xs[-1],ys[0]-y,y+hh-1-ys[-1])>8:continue
    ax0,ax1,ay0,ay1=xs[0],xs[-1],ys[0],ys[-1]
    hx=horizontal[ay0:ay1+1,ax0:ax1+1];vx=vertical[ay0:ay1+1,ax0:ax1+1]
    partial=False
    for q in edges(np.count_nonzero(hx,axis=1)>=max(25,(ax1-ax0)*0.20)):
        if min(abs(ay0+q-e) for e in ys)>8:partial=True
    for q in edges(np.count_nonzero(vx,axis=0)>=max(25,(ay1-ay0)*0.20)):
        if min(abs(ax0+q-e) for e in xs)>8:partial=True
    if partial:continue
    if any(not np.any(combined[max(0,j-3):j+4,max(0,i-3):i+4]) for i in xs for j in ys):continue
    candidates.append((xs,ys))
if len(candidates)!=1:emit("GRID_UNIQUE_CLOSED_FRAME_HOLD",candidate_count=len(candidates))
xs,ys=candidates[0]
if dest.exists() or dest.is_symlink():emit("GRID_DERIVATIVE_PATH_HOLD")
# Isolate cell interiors without rescaling or shifting coordinates. Only pixels
# identified by the directional rule masks in the qualified frame are whitened.
# Text touching a rule is not guaranteed to survive; the original is unchanged.
mask=np.zeros_like(gray)
x0,x1,y0,y1=xs[0],xs[-1],ys[0],ys[-1]
for y in ys:
    lo=max(0,y-8);hi=min(h,y+9);a=max(0,x0-8);b=min(w,x1+9)
    mask[lo:hi,a:b]|=horizontal[lo:hi,a:b]
for x in xs:
    lo=max(0,y0-8);hi=min(h,y1+9);a=max(0,x-8);b=min(w,x+9)
    mask[lo:hi,a:b]|=vertical[lo:hi,a:b]
clean=gray.copy();clean[mask!=0]=255
if not cv2.imwrite(str(dest),clean):emit("GRID_DERIVATIVE_WRITE_HOLD")
derived=hashlib.sha256(dest.read_bytes()).hexdigest().upper()
emit("CLOSED_RECTANGULAR_GRID_CANDIDATE",raster_sha256=sha,width=w,height=h,x_edges=xs,y_edges=ys,
     ocr_input_raster_sha256=derived,removed_rule_pixels=int(np.count_nonzero(mask)),transform="DIRECTIONAL_RULE_MASK_ONLY_SAME_COORDINATES",engine="OpenCV "+cv2.__version__,method="MORPHOLOGY_FULL_LENGTH_RULES",merged_cell_support="NOT_QUALIFIED")
