from PIL import Image,ImageDraw,ImageFont
import sys
im=Image.new('L',(1600,850),255);d=ImageDraw.Draw(im)
font=ImageFont.truetype('/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf',44)
xs=[50,550,1050,1550];ys=[70,300,530,760]
for x in xs:d.line((x,ys[0],x,ys[-1]),fill=0,width=5)
for y in ys:d.line((xs[0],y,xs[-1],y),fill=0,width=5)
rows=[['Indikator','Target 2026','Realisasi 2025'],['Dokumen','12 Laporan','10 Laporan'],['Paket','0 Paket','3 Paket']]
for r,row in enumerate(rows):
    for c,text in enumerate(row):d.text((xs[c]+35,ys[r]+80),text,font=font,fill=0)
im.save(sys.argv[1])
