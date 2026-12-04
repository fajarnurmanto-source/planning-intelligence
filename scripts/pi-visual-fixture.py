"""Create a two-page synthetic PDF: native text and independently generated raster text."""
import pathlib, sys, zlib
from PIL import Image, ImageDraw, ImageFont
out = pathlib.Path(sys.argv[1])
im = Image.new("L", (1200, 450), 255)
draw = ImageDraw.Draw(im)
font = ImageFont.truetype("/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf", 70)
draw.text((65, 130), "DOKUMEN ANGGARAN", font=font, fill=0)
draw.text((65, 240), "12345", font=font, fill=0)
def stream(data, extra=b""):
    return b"<< /Length "+str(len(data)).encode()+b" "+extra+b" >>\nstream\n"+data+b"\nendstream"
objs = [
    b"<< /Type /Catalog /Pages 2 0 R >>",
    b"<< /Type /Pages /Count 2 /Kids [3 0 R 5 0 R] >>",
    b"<< /Type /Page /Parent 2 0 R /MediaBox [0 0 600 225] /Resources << /Font << /F1 7 0 R >> >> /Contents 4 0 R >>",
    stream(b"BT /F1 24 Tf 30 130 Td (NATIVE 001) Tj ET"),
    b"<< /Type /Page /Parent 2 0 R /MediaBox [0 0 600 225] /Resources << /XObject << /Im0 8 0 R >> >> /Contents 6 0 R >>",
    stream(b"q 600 0 0 225 0 0 cm /Im0 Do Q"),
    b"<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>",
    stream(zlib.compress(im.tobytes()), b"/Type /XObject /Subtype /Image /Width 1200 /Height 450 /ColorSpace /DeviceGray /BitsPerComponent 8 /Filter /FlateDecode"),
]
data=bytearray(b"%PDF-1.4\n%\xe2\xe3\xcf\xd3\n"); offsets=[0]
for i,obj in enumerate(objs,1):
    offsets.append(len(data)); data.extend(str(i).encode()+b" 0 obj\n"+obj+b"\nendobj\n")
start=len(data)
data.extend(f"xref\n0 {len(offsets)}\n0000000000 65535 f \n".encode())
for x in offsets[1:]: data.extend(f"{x:010d} 00000 n \n".encode())
data.extend(f"trailer\n<< /Size {len(offsets)} /Root 1 0 R >>\nstartxref\n{start}\n%%EOF\n".encode())
out.write_bytes(data)
