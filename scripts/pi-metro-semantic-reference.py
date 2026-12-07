"""Independent selected Metro OOXML reference, built before candidate execution.
Verify explicit headers/merge spans and raw values; not authenticated semantic gold."""
import zipfile,xml.etree.ElementTree as E,sys,json,hashlib,pathlib,re
p=pathlib.Path(sys.argv[1]);sha=hashlib.file_digest(p.open('rb'),'sha256').hexdigest().upper()
assert sha=='18AF0CA3A8D66F32AB07D5829693157655BFE83A1F4676BEDE27F7B46F25979C'
S='{http://schemas.openxmlformats.org/spreadsheetml/2006/main}'
with zipfile.ZipFile(p) as z:
    def read(n):
        assert z.getinfo(n).file_size<16000000
        data=z.read(n);assert not re.search(rb'<!\s*(DOCTYPE|ENTITY)\b',data,re.I)
        return E.fromstring(data)
    def text(x):
        return ''.join(n.text or '' for n in x.iter(S+'t'))
    ss=[text(x) for x in read('xl/sharedStrings.xml').findall(S+'si')] if 'xl/sharedStrings.xml' in z.namelist() else []
    root=read('xl/worksheets/sheet1.xml')
    cells={x.attrib['r']:x for x in root.findall(S+'sheetData/'+S+'row/'+S+'c')}
    def val(k):
        x=cells[k];assert x.find(S+'f') is None and x.get('t')!='e'
        v=x.findtext(S+'v','')
        return ss[int(v)] if x.get('t')=='s' else text(x.find(S+'is')) if x.get('t')=='inlineStr' else v
    def norm(x):return ' '.join(x.split()).upper()
    assert norm(val('H6'))=='RENCANA 2026'
    assert norm(val('I7'))=='TARGET CAPAIAN KINERJA'
    assert norm(val('G6'))=='INDIKATOR KINERJA PROGRAM/KEGIATAN'
    merges={x.attrib['ref'] for x in root.findall(S+'mergeCells/'+S+'mergeCell')}
    assert {'G6:G7','H6:M6'}<=merges
    expected=[]
    for row in [13,14,15,16,17,19,20]:
        indicator=val('G'+str(row));raw=val('I'+str(row));unit=re.fullmatch(r'\d+\s+(dokumen|laporan|orang)',raw,re.I)
        assert unit
        expected.append(dict(row=row,indicator_raw=indicator,raw=raw,role_candidate='TARGET',year_candidate=2026,unit_candidate=unit.group(1).upper(),state='EXPLICIT_HEADER_CONTEXT_CANDIDATE'))
    # No explicit unit in the two preceding cells. Do not reinterpret storage 1 as 100%.
    negatives=[dict(row=row,raw=val('I'+str(row)),state='CONTEXT_OR_VALUE_HOLD',unit_candidate=None) for row in [11,12]]
print(json.dumps(dict(source_sha256=sha,expected=expected,negatives=negatives,reference_kind='INDEPENDENT_XML_SELECTED_HEADER_RELATION_SCOPE'),ensure_ascii=False))
