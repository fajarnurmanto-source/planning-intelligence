from PIL import Image,ImageDraw,ImageFont
import sys,os
im=Image.new('L',(1600,850),255);d=ImageDraw.Draw(im)
font=ImageFont.truetype(os.environ.get('PI_RASTER_FIXTURE_FONT','/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf'),44)
xs=[50,550,1050,1550];ys=[70,300,530,760]
for x in xs:d.line((x,ys[0],x,ys[-1]),fill=0,width=5)
for y in ys:d.line((xs[0],y,xs[-1],y),fill=0,width=5)
rows=[['Indikator','Target 2026','Realisasi 2025'],['Dokumen','12 Laporan','10 Laporan'],['Paket','0 Paket','3 Paket']]
for r,row in enumerate(rows):
    for c,text in enumerate(row):d.text((xs[c]+35,ys[r]+80),text,font=font,fill=0)
im.save(sys.argv[1])

import pathlib
im=Image.new('L',(1600,1050),255);d=ImageDraw.Draw(im)
xs=[50,550,1050,1550];ys=[60,250,440,700,970]
for x in (xs[0],xs[1],xs[3]):d.line((x,ys[0],x,ys[-1]),fill=0,width=5)
d.line((xs[2],ys[1],xs[2],ys[-1]),fill=0,width=5)
for y in (ys[0],ys[2],ys[3],ys[4]):d.line((xs[0],y,xs[-1],y),fill=0,width=5)
d.line((xs[1],ys[1],xs[-1],ys[1]),fill=0,width=5)
for x,y,txt in [(85,120,'Indikator'),(585,120,'Tahun 2026'),(585,310,'Target'),(1085,310,'Realisasi'),
                 (85,530,'Dokumen'),(585,530,'12 Laporan'),(1085,530,'10 Laporan'),
                 (85,790,'Paket'),(585,790,'0 Paket'),(1085,790,'3 Paket')]:
    d.text((x,y),txt,font=font,fill=0)
im.save(str(pathlib.Path(sys.argv[1]).with_name('merged.png')))
