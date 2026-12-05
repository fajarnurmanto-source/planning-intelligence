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
# Closed rectangular partitions: present, absent or ambiguous segments.
def partition(xs,ys,hm,vm,x0,y0):
    nr,nc=len(ys)-1,len(xs)-1
    parent=list(range(nr*nc))
    def root(i):
        while parent[i]!=i:
            parent[i]=parent[parent[i]];i=parent[i]
        return i
    def join(i,j):
        parent[root(i)]=root(j)
    def segment(mask,axis,pos,start,end):
        pad=min(8,max(2,(end-start)//8))
        lo,hi=start+pad,end-pad+1
        if hi<=lo:return None
        if axis=='h':a=mask[max(0,pos-4):pos+5,lo:hi];coverage=np.mean(np.any(a,axis=0))
        else:a=mask[lo:hi,max(0,pos-4):pos+5];coverage=np.mean(np.any(a,axis=1))
        return 1 if coverage>=0.90 else 0 if coverage<=0.05 else None
    short_rules=[]
    def qualified_short(axis,pos,start,end):
        # A short divider may be removed by the page-wide morphology kernel.
        # Only test axes already observed in other parts of the same grid.
        length=end-start
        kernel=max(25,(w if axis=='h' else h)//30)
        if length>kernel+8 or length<12:return False
        a,b=start+3,end-2
        if b<=a:return False
        if axis=='h':
            patch=bw[max(0,pos-5):pos+6,a:b]
            k=cv2.getStructuringElement(cv2.MORPH_RECT,(max(5,int((b-a)*0.75)),1))
            strong=cv2.morphologyEx(patch,cv2.MORPH_OPEN,k)
            coverage=np.mean(np.any(strong,axis=0))
        else:
            patch=bw[a:b,max(0,pos-5):pos+6]
            k=cv2.getStructuringElement(cv2.MORPH_RECT,(1,max(5,int((b-a)*0.75))))
            strong=cv2.morphologyEx(patch,cv2.MORPH_OPEN,k)
            coverage=np.mean(np.any(strong,axis=1))
        if coverage<0.90:return False
        short_rules.append(dict(axis=axis,pos=pos,start=start,end=end))
        return True
    absent=[]
    for r in range(nr+1):
        for c in range(nc):
            z=segment(hm,'h',ys[r]-y0,xs[c]-x0,xs[c+1]-x0)
            if z!=1 and qualified_short('h',ys[r],xs[c],xs[c+1]):z=1
            if z is None or (r in (0,nr) and z!=1):return None
            if z==0:
                join((r-1)*nc+c,r*nc+c);absent.append(((r-1)*nc+c,r*nc+c))
    for r in range(nr):
        for c in range(nc+1):
            z=segment(vm,'v',xs[c]-x0,ys[r]-y0,ys[r+1]-y0)
            if z!=1 and qualified_short('v',xs[c],ys[r],ys[r+1]):z=1
            if z is None or (c in (0,nc) and z!=1):return None
            if z==0:
                join(r*nc+c-1,r*nc+c);absent.append((r*nc+c-1,r*nc+c))
    groups={}
    for i in range(nr*nc):groups.setdefault(root(i),[]).append(i)
    absent={tuple(sorted(x)) for x in absent}
    out=[]
    for group in groups.values():
        rs=[i//nc for i in group];cs=[i%nc for i in group]
        r0,r1,c0,c1=min(rs),max(rs),min(cs),max(cs)
        if len(group)!=(r1-r0+1)*(c1-c0+1):return None
        for r in range(r0,r1+1):
            for c in range(c0,c1+1):
                i=r*nc+c
                if r<r1 and (i,i+nc) not in absent:return None
                if c<c1 and (i,i+1) not in absent:return None
        out.append(dict(row=r0+1,row_end=r1+1,column=c0+1,column_end=c1+1))
    return sorted(out,key=lambda z:(z['row'],z['column'])),short_rules
candidates=[]
for label,(x,y,ww,hh,area) in enumerate(stats[1:],1):
    x,y,ww,hh,area=map(int,(x,y,ww,hh,area))
    if ww<100 or hh<100 or area<500:continue
    component=labels[y:y+hh,x:x+ww]==label
    a=horizontal[y:y+hh,x:x+ww]*component;b=vertical[y:y+hh,x:x+ww]*component
    ys=[y+i for i in edges(np.count_nonzero(a,axis=1)>=max(25,0.12*ww))]
    xs=[x+i for i in edges(np.count_nonzero(b,axis=0)>=max(25,0.12*hh))]
    if len(xs)<3 or len(ys)<3 or len(xs)>101 or len(ys)>101:continue
    if min(np.diff(xs))<12 or min(np.diff(ys))<12 or (len(xs)-1)*(len(ys)-1)>1000:continue
    if max(xs[0]-x,x+ww-1-xs[-1],ys[0]-y,y+hh-1-ys[-1])>8:continue
    partitioned=partition(xs,ys,a,b,x,y)
    if partitioned is None:continue
    cells,short_rules=partitioned
    candidates.append((xs,ys,cells,label,short_rules))
if len(candidates)!=1:emit("GRID_UNIQUE_CLOSED_FRAME_HOLD",candidate_count=len(candidates))
xs,ys,cells,label,short_rules=candidates[0]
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
mask[labels!=label]=0
# Only qualified short-rule bands on observed axes, never an inferred grid line.
for rule in short_rules:
    pos,start,end=rule['pos'],rule['start'],rule['end']
    if rule['axis']=='v':
        lo,hi=max(0,pos-5),min(w,pos+6)
        band=bw[start:end+1,lo:hi]
        k=cv2.getStructuringElement(cv2.MORPH_RECT,(1,max(5,int((end-start)*0.65))))
        mask[start:end+1,lo:hi]|=cv2.morphologyEx(band,cv2.MORPH_OPEN,k)
    else:
        lo,hi=max(0,pos-5),min(h,pos+6)
        band=bw[lo:hi,start:end+1]
        k=cv2.getStructuringElement(cv2.MORPH_RECT,(max(5,int((end-start)*0.65)),1))
        mask[lo:hi,start:end+1]|=cv2.morphologyEx(band,cv2.MORPH_OPEN,k)
clean=gray.copy();clean[mask!=0]=255
if not cv2.imwrite(str(dest),clean):emit("GRID_DERIVATIVE_WRITE_HOLD")
derived=hashlib.sha256(dest.read_bytes()).hexdigest().upper()
emit("CLOSED_RECTANGULAR_GRID_CANDIDATE",raster_sha256=sha,width=w,height=h,x_edges=xs,y_edges=ys,
     ocr_input_raster_sha256=derived,removed_rule_pixels=int(np.count_nonzero(mask)),transform="DIRECTIONAL_RULE_MASK_ONLY_SAME_COORDINATES",engine="OpenCV "+cv2.__version__,method="MORPHOLOGY_SEGMENT_RECTANGULAR_PARTITION",cell_rectangles=cells,short_rule_candidates=short_rules,merged_cell_support="EXPLICIT_SEGMENT_PARTITION_CANDIDATE")
