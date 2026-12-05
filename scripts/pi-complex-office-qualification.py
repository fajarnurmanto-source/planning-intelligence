"""Compare official workbook physical cells and merge ranges using independent XML.
No formula execution, no redistribution of the original or extracted texts."""
import pathlib, subprocess, sys, json, hashlib, re
root=pathlib.Path(sys.argv[1])
sources=[
 ("METRO-DINKES-RENJA-2026","https://datakesehatan.metrokota.go.id/resources/49/download"),
 ("KLATEN-RPJMD-INVESTASI-2025","https://satudata.klaten.go.id/dataset/99b1413f-2a5b-4785-a342-333ace899424/resource/ba7cd619-4afb-4da3-98e2-0745688394c8/download/realisasi-total-terhadap-target-investasi.xlsx")]
passed=0
for name,url in sources:
    p=root/(name+'.xlsx')
    out=dict(id=name,url=url,state='EXTERNAL_SOURCE_HOLD',numeric_admission=0,production_admission='DENIED')
    try:
        r=subprocess.run(['curl','--fail','--silent','--show-error','--proto','=https','--connect-timeout','10','--max-time','45','--max-filesize','16777216','-o',str(p),'--write-out','%{http_code}',url],capture_output=True,timeout=55)
        out.update(http=r.stdout.decode(errors='replace'),curl_exit=r.returncode)
        if r.returncode or not p.is_file():continue
        with p.open('rb') as f:magic=f.read(4)
        if magic!=b'PK\x03\x04':out['state']='SOURCE_FORMAT_HOLD';continue
        sha=hashlib.file_digest(p.open('rb'),'sha256').hexdigest().upper()
        out.update(sha256=sha,bytes=p.stat().st_size,state='INDEPENDENT_REFERENCE_HOLD')
        q=subprocess.run([sys.executable,'scripts/pi-office-independent-reference.py',str(p)],capture_output=True,timeout=45)
        if q.returncode or len(q.stdout)>16000000:continue
        expected=json.loads(q.stdout)
        if expected['sha256']!=sha:out['state']='SOURCE_PIN_HOLD';continue
        merges=sum(len(x) for x in expected['merged_ranges'].values())
        out.update(expected=len(expected['records']),expected_merges=merges,state='PI_ENGINE_HOLD')
        q=subprocess.run(['php','-r','require "laravel/vendor/autoload.php"; try{$r=(new App\Services\Pi\Development\DocumentEvidenceCatalogue)->read("OFFICE-REAL",$argv[1],$argv[2]);echo json_encode($r,JSON_THROW_ON_ERROR);}catch(Throwable $e){fwrite(STDERR,$e->getMessage());exit(1);}',str(p),sha],capture_output=True,timeout=60)
        if q.returncode or len(q.stdout)>24000000:
            code=q.stderr.decode(errors='replace').strip()
            if code.startswith('PI_') and len(code)<150:out['engine_hold']=code
            continue
        r=json.loads(q.stdout)
        actual={x['locator']:x['text_sha256'] for x in r['records']}
        ranges={name:[m['range'] for m in s['merged_ranges']] for name,s in r['coverage']['sheets'].items()}
        out.update(actual=len(actual),exact=sum(actual.get(k)==v for k,v in expected['records'].items()),missing=len(expected['records'].keys()-actual.keys()),extra=len(actual.keys()-expected['records'].keys()),merge_ranges_match=ranges==expected['merged_ranges'],sheet_count=len(ranges),formula_cells=sum(bool(x['metadata'].get('formula_present')) for x in r['records']))
        if name=="METRO-DINKES-RENJA-2026" and sha=="18AF0CA3A8D66F32AB07D5829693157655BFE83A1F4676BEDE27F7B46F25979C":
            rows={}
            for c in r['records']:
                m=re.fullmatch(r'([A-Z]+)([0-9]+)',c['metadata']['cell'])
                if not m:continue
                n=int(m[2]);v=' '.join(c['text'].split())
                if n<=20 and v and len(v)<=200:rows.setdefault(n,[]).append([m[1],v])
            print('PI_METRO_HEADER_SCOPE='+json.dumps(rows,ensure_ascii=False),flush=True)
            print('PI_METRO_MERGE_SCOPE='+json.dumps(ranges,ensure_ascii=False),flush=True)
        if actual==expected['records'] and ranges==expected['merged_ranges'] and merges>0 and r['production_admission']=='DENIED':
            out['state']='EXACT_COMPLEX_OFFICE_SCOPE_PASS';passed+=1
        else:out['state']='COMPLEX_SCOPE_HOLD'
    except (OSError,ValueError,KeyError,subprocess.TimeoutExpired):
        out['state']='ACQUISITION_OR_REFERENCE_HOLD'
    finally:
        p.unlink(missing_ok=True)
        print('PI_COMPLEX_OFFICE='+json.dumps(out,separators=(',',':')),flush=True)
    if passed:break
print('PI_COMPLEX_OFFICE_SUMMARY='+json.dumps(dict(passed=passed,semantic_accuracy='NOT_ASSESSED',numeric_admission=0,production_admission='DENIED')),flush=True)
if not passed:sys.exit(1)
